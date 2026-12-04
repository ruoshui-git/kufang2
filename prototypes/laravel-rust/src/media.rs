use std::{
    collections::BTreeSet,
    env, fs,
    io::{BufReader, Cursor, Read, Seek, SeekFrom, Write},
    path::{Path, PathBuf},
    time::Duration as ReadDuration,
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
use tokio::{
    io::AsyncWriteExt,
    sync::{Semaphore, SemaphorePermit},
};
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
const READ_DEADLINE: ReadDuration = ReadDuration::from_secs(5);
static UPLOADS: Semaphore = Semaphore::const_new(4);
static STAGED_BYTES: Semaphore = Semaphore::const_new(2 * IMAGE_LIMIT);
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
    let (width, height) = decoder(path, format)?
        .into_dimensions()
        .map_err(|_| Error::code("UNSUPPORTED_MEDIA"))?;
    if u64::from(width) * u64::from(height) > 50_000_000 {
        return Err(Error::code("LIMIT"));
    }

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

    decoder(path, format)?
        .decode()
        .map_err(|_| Error::code("UNSUPPORTED_MEDIA"))
}

fn format(media: &str) -> Result<ImageFormat> {
    if media.eq_ignore_ascii_case("image/jpeg") {
        Ok(ImageFormat::Jpeg)
    } else if media.eq_ignore_ascii_case("image/png") {
        Ok(ImageFormat::Png)
    } else {
        Err(Error::code("UNSUPPORTED_MEDIA"))
    }
}

pub async fn thumbnail(digest: &str, content_type: &str) -> Result<(String, i64)> {
    if !valid_digest(digest) {
        return Err(Error::code("FILE_REQUIRED"));
    }
    let permit = DECODER.acquire().await.expect("decoder semaphore is open");
    let path = root().join(digest);
    let kind = format(content_type)?;
    tokio::task::spawn_blocking(move || {
        let _permit = permit;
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
    .map_err(|_| Error::code("RETRYABLE"))?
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

struct Admission {
    _request: SemaphorePermit<'static>,
    _bytes: SemaphorePermit<'static>,
}

impl Admission {
    fn take(size: usize) -> Result<Self> {
        let retry = |_| Error::code("RETRYABLE");
        // An unbounded body can consume its full reservation. A known length
        // reserves less, and stream enforces that smaller limit as well.
        Ok(Self {
            _request: UPLOADS.try_acquire().map_err(retry)?,
            _bytes: STAGED_BYTES.try_acquire_many(size as u32).map_err(retry)?,
        })
    }
}

async fn discard_oversized_prefix(mut body: Body) {
    // Some clients finish sending before reading the 413. Stop at the normal
    // body limit even if the peer declares more bytes or never sends EOF.
    let mut remaining = IMAGE_LIMIT;
    while let Some(Ok(frame)) = body.frame().await {
        if let Some(bytes) = frame.data_ref() {
            remaining = remaining.saturating_sub(bytes.len());
            if remaining == 0 {
                return;
            }
        }
    }
}

async fn stream(mut body: Body, limit: usize) -> Result<(NamedTempFile, String, i64)> {
    tokio::fs::create_dir_all(root()).await.map_err(media_io)?;
    let tmp = NamedTempFile::new_in(root()).map_err(media_io)?;
    let mut output = tokio::fs::File::from_std(tmp.reopen().map_err(media_io)?);
    let mut size = 0;
    let mut digest = Sha256::new();
    while let Some(frame) = body.frame().await {
        if let Ok(bytes) = frame
            .map_err(|_| Error::code("UNSUPPORTED_MEDIA"))?
            .into_data()
        {
            size += bytes.len();
            if size > limit {
                return Err(Error::code("LIMIT"));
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
    let mut types = parts.headers.get_all(header::CONTENT_TYPE).iter();
    let kind = types
        .next()
        .and_then(|value| value.to_str().ok())
        .filter(|_| types.next().is_none())
        .ok_or_else(|| Error::code("UNSUPPORTED_MEDIA"))
        .and_then(format);
    let limit = parts
        .headers
        .get(header::CONTENT_LENGTH)
        .and_then(|value| value.to_str().ok()?.parse::<usize>().ok())
        .unwrap_or(IMAGE_LIMIT);
    if limit > IMAGE_LIMIT {
        if !parts.headers.contains_key(header::EXPECT)
            && let Ok(_admission) = Admission::take(0)
        {
            let _ = tokio::time::timeout(READ_DEADLINE, discard_oversized_prefix(body)).await;
        }
        return Err(kind.err().unwrap_or_else(|| Error::code("LIMIT")));
    }
    let kind = kind?;
    let media = kind.to_mime_type();
    let admission = Admission::take(limit)?;
    let (file, actual, size) = tokio::time::timeout(READ_DEADLINE, stream(body, limit))
        .await
        .map_err(|_| Error::code("RETRYABLE"))??;
    let permit = DECODER.acquire().await.expect("decoder semaphore is open");
    let (file, admission) = tokio::task::spawn_blocking(move || {
        let _permit = permit;
        decode(file.path(), kind)?;
        Ok::<_, Error>((file, admission))
    })
    .await
    .map_err(|_| Error::code("RETRYABLE"))??;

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
        let replay = receipt.replay(&digest)?;
        db::verify_session(&mut tx, &credentials, hooks.now(), actor, false).await?;
        tx.commit().await?;
        return Ok(replay);
    }
    let id = Uuid::new_v4();
    db::advisory(&mut tx, "blob", &actual, true).await?;
    hooks.gate(&mut tx, 1).await?;
    let durable_digest = actual.clone();
    tokio::task::spawn_blocking(move || {
        let _admission = admission;
        durable(file, &durable_digest)
    })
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

pub struct Evidence<'a> {
    reference: &'a Value,
    digest: String,
    length: i64,
    expires: Instant,
}

pub async fn guard_evidence<'a>(
    db: &mut PgConnection,
    actor: Uuid,
    evidence: &'a [Value],
) -> Result<Vec<Evidence<'a>>> {
    let mut pending = Vec::with_capacity(evidence.len());
    for reference in evidence {
        let (digest, length, expires) =
            sqlx::query_as("SELECT s.digest::text,b.byte_length,s.expires_at FROM staged_upload s JOIN blob b USING(digest)
                WHERE s.id=$1 AND s.actor_id=$2")
            .bind(reference.uuid("uploadId")).bind(actor).fetch_optional(&mut *db).await?
            .ok_or_else(|| Error::code("NOT_FOUND"))?;
        pending.push(Evidence {
            reference,
            digest,
            length,
            expires,
        });
    }
    let digests: BTreeSet<_> = pending.iter().map(|entry| &entry.digest).collect();
    for digest in digests {
        db::advisory(db, "blob", digest, true).await?;
    }
    Ok(pending)
}

pub async fn validate_evidence(now: Instant, evidence: &[Evidence<'_>]) -> Result<()> {
    let mut seen = BTreeSet::new();
    for (index, entry) in evidence.iter().enumerate() {
        if !seen.insert(&entry.digest) {
            return Err(Error::at(
                "IDENTITY_CONFLICT",
                format!("/evidence/{index}/uploadId"),
            ));
        }
    }
    for (index, entry) in evidence.iter().enumerate() {
        if entry.expires <= now || bytes(&entry.digest, entry.length).await.is_err() {
            return Err(Error::at(
                "FILE_REQUIRED",
                format!("/evidence/{index}/uploadId"),
            ));
        }
    }
    Ok(())
}

pub async fn associate(
    db: &mut PgConnection,
    actor: Uuid,
    event: i64,
    now: Instant,
    evidence: &[Evidence<'_>],
) -> Result<()> {
    for Evidence {
        reference, digest, ..
    } in evidence
    {
        sqlx::query("INSERT INTO attachment(id,digest,event_id,role,required,filename) VALUES ($1,$2,$3,'evidence',$4,$5)")
            .bind(Uuid::new_v4()).bind(digest).bind(event).bind(reference["required"].as_bool().unwrap())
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
