use std::{
    env, fs,
    io::{BufReader, Cursor, Read, Seek, SeekFrom, Write},
    path::{Path, PathBuf},
};

use axum::{
    body::Body,
    extract::Request,
    http::{HeaderValue, header},
    response::{IntoResponse, Response},
};
use chrono::Duration;
use http_body_util::BodyExt;
use image::{DynamicImage, GenericImageView, ImageFormat, ImageReader};
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, PgConnection};
use tempfile::NamedTempFile;
use tokio::{io::AsyncWriteExt, sync::Semaphore};
use uuid::Uuid;

use crate::{
    catalog,
    db::{self, Acl, Credentials, Hooks, Resource, Scope},
    error::{Error, Result},
    http::{self, State},
    reads,
    wire::{self, Input, Instant},
};

pub const PROFILE: &str = "256";
pub const IMAGE_LIMIT: usize = 16 * 1024 * 1024;
static DECODER: Semaphore = Semaphore::const_new(1);

fn root() -> PathBuf {
    env::var_os("KUFANG_MEDIA_ROOT")
        .map(PathBuf::from)
        .unwrap_or_else(|| "/media".into())
}

fn media_io(error: std::io::Error) -> Error {
    eprintln!("Private media I/O failed: {}", error.kind());
    Error::code("RETRYABLE")
}

pub fn valid_digest(text: &str) -> bool {
    text.len() == 64
        && text
            .bytes()
            .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
}

fn durable(file: NamedTempFile, digest: &str) -> Result<()> {
    file.as_file().sync_all().map_err(media_io)?;
    file.persist(root().join(digest))
        .map_err(|err| media_io(err.error))?;
    fs::File::open(root())
        .and_then(|dir| dir.sync_all())
        .map_err(media_io)?;
    Ok(())
}

pub fn store(bytes: &[u8]) -> Result<String> {
    let digest = wire::digest(bytes);
    let mut file = NamedTempFile::new_in(root()).map_err(media_io)?;
    file.write_all(bytes).map_err(media_io)?;
    durable(file, &digest)?;
    Ok(digest)
}

pub async fn bytes(digest: &str, length: i64) -> Result<Vec<u8>> {
    if !valid_digest(digest) {
        return Err(Error::code("FILE_REQUIRED"));
    }
    let path = root().join(digest);
    let size = tokio::fs::metadata(&path)
        .await
        .map_err(|_| Error::code("FILE_REQUIRED"))?
        .len();
    if size != length as u64 {
        return Err(Error::code("FILE_REQUIRED"));
    }
    let bytes = tokio::fs::read(path)
        .await
        .map_err(|_| Error::code("FILE_REQUIRED"))?;
    if wire::digest(&bytes) != digest {
        return Err(Error::code("FILE_REQUIRED"));
    }
    Ok(bytes)
}

fn decoder(path: &Path, format: ImageFormat) -> Result<ImageReader<BufReader<fs::File>>> {
    let file = fs::File::open(path).map_err(media_io)?;
    Ok(ImageReader::with_format(BufReader::new(file), format))
}

fn decode(path: &Path, format: ImageFormat) -> Result<DynamicImage> {
    // The decoder can finish a frame before consuming the file terminator.
    let end: &[u8] = match format {
        ImageFormat::Png => b"\x00\x00\x00\x00IEND\xaeB`\x82",
        ImageFormat::Jpeg => b"\xff\xd9",
        _ => unreachable!("allowed upload formats"),
    };
    let mut file = fs::File::open(path).map_err(media_io)?;
    let mut actual = [0; 12];
    if file
        .seek(SeekFrom::End(-(end.len() as i64)))
        .and_then(|_| file.read_exact(&mut actual[..end.len()]))
        .is_err()
        || &actual[..end.len()] != end
    {
        return Err(Error::code("UNSUPPORTED_MEDIA"));
    }

    let (width, height) = decoder(path, format)?
        .into_dimensions()
        .map_err(|_| Error::code("UNSUPPORTED_MEDIA"))?;
    if u64::from(width) * u64::from(height) > 50_000_000 {
        return Err(Error::code("LIMIT"));
    }
    decoder(path, format)?
        .decode()
        .map_err(|_| Error::code("UNSUPPORTED_MEDIA"))
}

fn format(media: &str) -> Result<ImageFormat> {
    match media {
        "image/jpeg" => Ok(ImageFormat::Jpeg),
        "image/png" => Ok(ImageFormat::Png),
        _ => Err(Error::code("UNSUPPORTED_MEDIA")),
    }
}

pub async fn thumbnail(digest: &str, content_type: &str) -> Result<(String, i64)> {
    if !valid_digest(digest) {
        return Err(Error::code("FILE_REQUIRED"));
    }
    let permit = DECODER.acquire().await.expect("decoder semaphore is open");
    let path = root().join(digest);
    let kind = format(content_type)?;
    let encoded = tokio::task::spawn_blocking(move || {
        let image = decode(&path, kind)?;
        let (width, height) = image.dimensions();
        let resized = if width > 256 || height > 256 {
            image.thumbnail(256, 256)
        } else {
            image
        };
        let mut encoded = Cursor::new(Vec::new());
        resized
            .write_to(&mut encoded, kind)
            .map_err(|_| Error::code("RETRYABLE"))?;
        let bytes = encoded.into_inner();
        Ok::<_, Error>((store(&bytes)?, bytes.len() as i64))
    })
    .await
    .map_err(|_| Error::code("RETRYABLE"))?;
    drop(permit);
    encoded
}

pub async fn record_blob(
    db: &mut PgConnection,
    digest: &str,
    bytes: i64,
    media: &str,
    now: Instant,
) -> Result<()> {
    sqlx::query(
        "INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES ($1,$2,$3,$4)
        ON CONFLICT(digest) DO NOTHING",
    )
    .bind(digest)
    .bind(bytes)
    .bind(media)
    .bind(now)
    .execute(db)
    .await?;
    Ok(())
}

async fn oversized(mut body: Body) -> Error {
    // Keep the connection available for the 413 while a client is still sending
    // its request. No rejected bytes go to the temporary file or decoder.
    while let Some(Ok(_)) = body.frame().await {}
    Error::code("LIMIT")
}

async fn stream(body: Body) -> Result<(NamedTempFile, String, i64)> {
    tokio::fs::create_dir_all(root()).await.map_err(media_io)?;
    let tmp = NamedTempFile::new_in(root()).map_err(media_io)?;
    let mut output = tokio::fs::File::from_std(tmp.reopen().map_err(media_io)?);
    let mut body = body;
    let mut size = 0;
    let mut digest = Sha256::new();
    while let Some(frame) = body.frame().await {
        if let Ok(bytes) = frame
            .map_err(|_| Error::code("UNSUPPORTED_MEDIA"))?
            .into_data()
        {
            size += bytes.len();
            if size > IMAGE_LIMIT {
                drop(output);
                drop(tmp);
                return Err(oversized(body).await);
            }
            digest.update(&bytes);
            output.write_all(&bytes).await.map_err(media_io)?;
        }
    }
    output.flush().await.map_err(media_io)?;
    Ok((tmp, hex::encode(digest.finalize()), size as i64))
}

pub async fn upload(state: &State, request: Request) -> Result<Response> {
    let (parts, body) = request.into_parts();
    let media = parts
        .headers
        .get(header::CONTENT_TYPE)
        .and_then(|value| value.to_str().ok())
        .ok_or_else(|| Error::code("UNSUPPORTED_MEDIA"))?;
    let kind = format(media)?;
    if parts
        .headers
        .get(header::CONTENT_LENGTH)
        .and_then(|x| x.to_str().ok()?.parse::<usize>().ok())
        .is_some_and(|size| size > IMAGE_LIMIT)
    {
        return Err(oversized(body).await);
    }
    let (file, actual, size) = stream(body).await?;
    let path = file.path().to_owned();
    let permit = DECODER.acquire().await.expect("decoder semaphore is open");
    tokio::task::spawn_blocking(move || decode(&path, kind).map(drop))
        .await
        .map_err(|_| Error::code("RETRYABLE"))??;
    drop(permit);

    let credentials = Credentials::extract(&parts.headers)?;
    let hooks = Hooks::parse(&parts.headers, state.hooks)?;
    let mut tx = state.pool.begin().await?;
    hooks.gate(&mut tx, 5).await?;
    let actor = db::authenticate(&mut tx, &credentials, hooks.now(), true, None)
        .await?
        .id;
    if parts.headers.get_all("X-Content-Sha256").iter().count() != 1
        || parts
            .headers
            .get("X-Content-Sha256")
            .and_then(|value| value.to_str().ok())
            != Some(&actual)
    {
        return Err(Error::invalid("/digest"));
    }
    let command = "POST /uploads";
    let key = http::request_key(&parts.headers)?;
    let digest = wire::request_digest(
        command,
        &json!({}),
        &json!({"digest":actual,"mediaType":media}),
    );
    db::advisory(
        &mut tx,
        "request-receipt",
        &format!("{actor}:{command}:{key}"),
        true,
    )
    .await?;
    hooks.gate(&mut tx, 0).await?;
    if let Some(receipt) = http::Receipt::load(&mut tx, actor, command, key).await? {
        let acl = Acl::load(&mut tx, actor).await?;
        receipt.targets.check(&mut tx, &acl, actor).await?;
        return receipt.replay(&digest);
    }
    let id = Uuid::new_v4();
    db::advisory(&mut tx, "blob", &actual, true).await?;
    hooks.gate(&mut tx, 1).await?;
    let durable_digest = actual.clone();
    tokio::task::spawn_blocking(move || durable(file, &durable_digest))
        .await
        .map_err(|_| Error::code("RETRYABLE"))??;
    let now = hooks.now();
    record_blob(&mut tx, &actual, size, media, now).await?;
    sqlx::query("INSERT INTO staged_upload (id,actor_id,digest,expires_at) VALUES ($1,$2,$3,$4)")
        .bind(id)
        .bind(actor)
        .bind(&actual)
        .bind(now + Duration::hours(24))
        .execute(&mut *tx)
        .await?;
    let mut scope = Scope::default();
    scope.upload_ids.insert(id);
    scope.resources.insert(Resource {
        kind: "upload".to_owned(),
        id,
        owner_id: actor,
    });
    let envelope = json!({"data":{"uploadId":id,"digest":actual,"bytes":size}});
    http::Receipt::save(&mut tx, actor, command, key, &digest, scope, &envelope, 201).await?;
    hooks.before_commit(&mut tx, 0).await?;
    db::verify_session(&mut tx, &credentials, hooks.now(), actor, false).await?;
    tx.commit().await?;
    hooks.after_commit(&state.pool).await?;
    Ok(http::response(201, envelope, false))
}

async fn verified_evidence<'a>(
    db: &mut PgConnection,
    actor: Uuid,
    now: Instant,
    evidence: &'a [Value],
) -> Result<Vec<(&'a Value, String)>> {
    let mut pending = Vec::with_capacity(evidence.len());
    for (index, reference) in evidence.iter().enumerate() {
        let (digest, length, expires): (String, i64, Instant) =
            sqlx::query_as("SELECT s.digest::text,b.byte_length,s.expires_at FROM staged_upload s JOIN blob b USING(digest)
                WHERE s.id=$1 AND s.actor_id=$2")
            .bind(reference.uuid("uploadId")).bind(actor).fetch_optional(&mut *db).await?
            .ok_or_else(|| Error::code("NOT_FOUND"))?;
        pending.push((index, reference, digest, length, expires));
    }
    let digests: std::collections::BTreeSet<_> =
        pending.iter().map(|(_, _, digest, _, _)| digest).collect();
    for digest in digests {
        db::advisory(db, "blob", digest, true).await?;
    }
    let mut verified = Vec::with_capacity(evidence.len());
    for (index, reference, digest, length, expires) in pending {
        if expires <= now || bytes(&digest, length).await.is_err() {
            return Err(Error::at(
                "FILE_REQUIRED",
                format!("/evidence/{index}/uploadId"),
            ));
        }
        verified.push((reference, digest));
    }
    Ok(verified)
}

pub async fn validate_evidence(
    db: &mut PgConnection,
    actor: Uuid,
    now: Instant,
    evidence: &[Value],
) -> Result<()> {
    verified_evidence(db, actor, now, evidence).await.map(drop)
}

pub async fn associate(
    db: &mut PgConnection,
    actor: Uuid,
    event: i64,
    now: Instant,
    evidence: &[Value],
) -> Result<()> {
    for (reference, digest) in verified_evidence(db, actor, now, evidence).await? {
        sqlx::query("INSERT INTO attachment(id,digest,event_id,role,required,filename) VALUES ($1,$2,$3,'evidence',$4,$5)")
            .bind(Uuid::new_v4()).bind(&digest).bind(event).bind(reference["required"].as_bool().unwrap())
            .bind(reference.text("filename")).execute(&mut *db).await?;
        sqlx::query("INSERT INTO outbox(topic,schema_version,effect_key,event_id,actor_id,payload,state,run_after)
            VALUES ('thumbnail',1,$1,$2,$3,$4,'ready',$5) ON CONFLICT(topic,effect_key) DO NOTHING")
            .bind(format!("{digest}:{PROFILE}")).bind(event).bind(actor)
            .bind(json!({"originalDigest":digest,"profile":PROFILE})).bind(now).execute(&mut *db).await?;
    }
    Ok(())
}

#[derive(FromRow)]
struct Attachment {
    event_id: Option<i64>,
    item_id: Option<Uuid>,
    report_id: Option<Uuid>,
    place_id: Option<Uuid>,
    digest: String,
}

async fn attachment(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<Attachment> {
    let found: Attachment = sqlx::query_as(
        "SELECT event_id,item_id,report_id,place_id,digest::text FROM attachment WHERE id=$1 AND NOT detached",
    ).bind(id).fetch_optional(&mut *db).await?.ok_or_else(|| Error::code("NOT_FOUND"))?;
    if let Some(event) = found.event_id {
        reads::event_scope(db, acl, event).await?;
    }
    if let Some(item) = found.item_id {
        catalog::visible_item(db, acl, item).await?;
    }
    if let Some(report) = found.report_id {
        crate::reports::visible(db, acl, actor, report).await?;
    }
    if found.place_id.is_some_and(|place| !acl.can_read(place)) {
        return Err(Error::code("NOT_FOUND"));
    }
    Ok(found)
}

pub async fn check_attachment(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    id: Uuid,
) -> Result<()> {
    attachment(db, acl, actor, id).await.map(drop)
}

pub async fn delivery(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    id: Uuid,
    thumbnail: bool,
) -> Result<Response> {
    let parent = attachment(db, acl, actor, id).await?;
    let digest = if thumbnail {
        if parent.report_id.is_some() {
            return Err(Error::code("NOT_FOUND"));
        }
        let stored = sqlx::query_scalar::<_, String>(
            "SELECT digest::text FROM derivative WHERE original_digest=$1 AND profile=$2",
        )
        .bind(&parent.digest)
        .bind(PROFILE)
        .fetch_optional(&mut *db)
        .await?;
        let Some(digest) = stored else {
            let failed: bool = sqlx::query_scalar(
                "SELECT EXISTS(SELECT 1 FROM outbox WHERE topic='thumbnail' AND effect_key=$1 AND state='failed')",
            )
            .bind(format!("{}:{PROFILE}", parent.digest))
            .fetch_one(&mut *db)
            .await?;
            return Err(Error::code(if failed {
                "NOT_FOUND"
            } else {
                "FILE_PENDING"
            }));
        };
        digest
    } else {
        parent.digest
    };
    let (length, content_type): (i64, String) =
        sqlx::query_as("SELECT byte_length,media_type FROM blob WHERE digest=$1")
            .bind(&digest)
            .fetch_one(&mut *db)
            .await?;
    let payload = bytes(&digest, length).await?;
    let mut response = payload.into_response();
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_str(&content_type).map_err(|_| Error::code("INTERNAL"))?,
    );
    response.headers_mut().insert(
        "X-Content-Type-Options",
        HeaderValue::from_static("nosniff"),
    );
    Ok(response)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn image_transport_accepts_complete_files_of_the_declared_format() {
        let source = DynamicImage::new_rgb8(4, 2);
        for format in [ImageFormat::Jpeg, ImageFormat::Png] {
            let mut bytes = Cursor::new(Vec::new());
            source.write_to(&mut bytes, format).unwrap();
            let bytes = bytes.into_inner();
            let mut file = NamedTempFile::new().unwrap();
            file.write_all(&bytes).unwrap();
            assert_eq!(decode(file.path(), format).unwrap().dimensions(), (4, 2));
            file.as_file().set_len(bytes.len() as u64 - 1).unwrap();
            assert!(matches!(
                decode(file.path(), format),
                Err(Error::Wire("UNSUPPORTED_MEDIA", None))
            ));
        }
    }
}
