use std::collections::BTreeSet;

use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection, PgPool};
use uuid::Uuid;

use crate::{
    catalog,
    db::{Acl, Mode, Resource, Scope},
    error::{Error, Result},
    media,
    reads::{self, Filter},
    wire::{self, Input, Instant},
};

#[derive(FromRow)]
pub struct Report {
    actor_id: Uuid,
    query: Value,
    scope: Vec<Uuid>,
    state: String,
    as_of: Option<Instant>,
    row_count: Option<i64>,
    result_digest: Option<String>,
}

impl Report {
    fn authorized(&self, acl: &Acl, account: Uuid) -> bool {
        self.actor_id == account
            && self
                .scope
                .iter()
                .all(|id| acl.can_read(*id) && acl.mode("report", Some(*id)) == Mode::Direct)
    }
}

async fn load(db: &mut PgConnection, id: Uuid) -> Result<Report> {
    sqlx::query_as("SELECT actor_id,query,scope,state,as_of,row_count,result_digest::text FROM report WHERE id=$1")
        .bind(id).fetch_optional(db).await?.ok_or_else(|| Error::code("NOT_FOUND"))
}

pub async fn visible(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<Report> {
    let report = load(db, id).await?;
    if !report.authorized(acl, actor) {
        return Err(Error::code("NOT_FOUND"));
    }
    Ok(report)
}

pub async fn read(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<Value> {
    let report = visible(db, acl, actor, id).await?;
    let attachment: Option<Uuid> =
        sqlx::query_scalar("SELECT id FROM attachment WHERE report_id=$1 AND NOT detached")
            .bind(id)
            .fetch_optional(db)
            .await?;
    let manifest = report.as_of.map(|as_of| json!({"query":report.query,"asOf":wire::timestamp(as_of),
        "rowCount":report.row_count.expect("ready row count").to_string(),"digest":report.result_digest}));
    Ok(json!({"id":id,"status":report.state,"attachmentId":attachment,"manifest":manifest}))
}

fn filter(query: &Value) -> Result<Filter> {
    let parameters = query
        .as_object()
        .expect("normalized report filters")
        .iter()
        .filter_map(|(key, value)| value.as_str().map(|value| (key.clone(), value.to_owned())))
        .collect();
    Filter::parse(&parameters)
}

pub async fn references(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    query: &Value,
) -> Result<Scope> {
    let filter = filter(query)?;
    let mut scope = Scope::default();
    if let Some(place) = filter.place
        && acl.visible_place(place)?.storable
    {
        scope.place_ids.insert(place);
    }
    for (kind, id) in [
        (
            "report_filter_place",
            filter
                .place
                .filter(|place| !scope.place_ids.contains(place)),
        ),
        ("report_filter_lot", filter.lot),
        ("report_filter_unit", filter.unit),
    ] {
        if let Some(id) = id {
            scope.resources.insert(Resource {
                kind: kind.to_owned(),
                id,
                owner_id: actor,
            });
        }
    }
    scope.item_ids.extend(filter.item);
    if let Some(lot) = filter.lot {
        let item: Uuid = sqlx::query_scalar("SELECT item_id FROM lot WHERE id=$1")
            .bind(lot)
            .fetch_optional(&mut *db)
            .await?
            .ok_or_else(|| Error::code("NOT_FOUND"))?;
        scope.item_ids.insert(item);
    }
    if let Some(unit) = filter.unit {
        let exists: bool =
            sqlx::query_scalar("SELECT EXISTS(SELECT 1 FROM tracked_unit WHERE id=$1)")
                .bind(unit)
                .fetch_one(&mut *db)
                .await?;
        if !exists || !catalog::unit_visible(db, acl, unit).await? {
            return Err(Error::code("NOT_FOUND"));
        }
    }
    for id in &scope.item_ids {
        catalog::visible_item(db, acl, *id).await?;
    }
    Ok(scope)
}

pub async fn check_receipt(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<()> {
    let report = visible(db, acl, actor, id).await?;
    // Also covers receipts that predate explicit filters in the stored scope.
    references(db, acl, actor, &report.query).await?;
    Ok(())
}

pub async fn request(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    query: &Value,
    scope: &mut Scope,
) -> Result<Value> {
    let filter = filter(query)?;
    let report_leaves: BTreeSet<_> = acl
        .leaves(None)
        .into_iter()
        .filter(|id| acl.mode("report", Some(*id)) == Mode::Direct)
        .collect();
    if report_leaves.is_empty()
        || filter
            .place
            .is_some_and(|place| acl.mode("report", Some(place)) != Mode::Direct)
    {
        return Err(Error::code("FORBIDDEN"));
    }
    let leaves = acl.visible_leaves(filter.place);
    let frozen: Vec<_> = leaves.intersection(&report_leaves).copied().collect();
    let id = Uuid::new_v4();
    sqlx::query("INSERT INTO report(id,actor_id,query,scope,state) VALUES ($1,$2,$3,$4,'queued')")
        .bind(id)
        .bind(actor)
        .bind(query)
        .bind(&frozen)
        .execute(&mut *db)
        .await?;
    sqlx::query("INSERT INTO outbox(topic,schema_version,effect_key,report_id,actor_id,payload,state,run_after)
        VALUES ('holdings_csv',1,$1,$2,$3,$4,'ready',$5)")
        .bind(id.to_string()).bind(id).bind(actor).bind(json!({"reportId":id})).bind(now).execute(db).await?;
    scope.place_ids.extend(frozen);
    scope.resources.insert(Resource {
        kind: "report".to_owned(),
        id,
        owner_id: actor,
    });
    Ok(json!({"id":id,"status":"queued"}))
}

pub struct Artifact {
    pub snapshot: String,
    pub cutoff: Instant,
    pub row_count: i64,
    pub size: i64,
    pub digest: String,
}

const HEADER: [&str; 10] = [
    "placeId",
    "itemId",
    "lotId",
    "unitId",
    "condition",
    "qty",
    "baseUnit",
    "itemCode",
    "itemName",
    "expiry",
];

fn csv_line<'a>(out: &mut String, cells: impl IntoIterator<Item = (&'a str, bool)>) {
    for (index, (cell, staff_text)) in cells.into_iter().enumerate() {
        if index > 0 {
            out.push(',');
        }
        out.push('"');
        if staff_text
            && cell
                .trim_start_matches(' ')
                .starts_with(['=', '+', '-', '@', '\t', '\r', '\n'])
        {
            out.push('\'');
        }
        for ch in cell.chars() {
            if ch == '"' {
                out.push('"');
            }
            out.push(ch);
        }
        out.push('"');
    }
    out.push('\n');
}

pub async fn generate(pool: &PgPool, id: Uuid, actor: Uuid, now: Instant) -> Result<Artifact> {
    let mut tx = pool.begin().await?;
    sqlx::query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY")
        .execute(&mut *tx)
        .await?;
    let report = load(&mut tx, id).await?;
    let acl = Acl::load(&mut tx, actor).await?;
    if !active(&mut tx, actor).await? || !report.authorized(&acl, actor) {
        return Err(Error::code("FORBIDDEN"));
    }
    let snapshot: String = sqlx::query_scalar("SELECT pg_current_snapshot()::text")
        .fetch_one(&mut *tx)
        .await?;
    let filter = filter(&report.query)?;
    let cutoff = filter.cutoff.unwrap_or(now);
    let rows = reads::holdings(&mut tx, &filter, cutoff, report.scope, false, None, None).await?;
    tx.commit().await?;

    let mut csv = String::new();
    csv_line(&mut csv, HEADER.map(|name| (name, false)));
    for row in &rows {
        let row = row.response();
        csv_line(
            &mut csv,
            HEADER.map(|key| {
                (
                    row.opt_text(key).unwrap_or_default(),
                    matches!(key, "baseUnit" | "itemCode" | "itemName"),
                )
            }),
        );
    }
    let size = csv.len() as i64;
    let digest = tokio::task::spawn_blocking(move || media::store(csv.as_bytes()))
        .await
        .map_err(|_| Error::code("RETRYABLE"))??;
    Ok(Artifact {
        snapshot,
        cutoff,
        row_count: rows.len() as i64,
        size,
        digest,
    })
}

pub async fn active(db: &mut PgConnection, actor: Uuid) -> Result<bool> {
    Ok(
        sqlx::query_scalar("SELECT enabled FROM account WHERE id=$1")
            .bind(actor)
            .fetch_optional(db)
            .await?
            .unwrap_or(false),
    )
}

pub async fn guard(db: &mut PgConnection, actor: Uuid, id: Uuid) -> Result<bool> {
    crate::db::lock_accounts(db, [(actor, false)]).await?;
    crate::db::advisory(db, "report", &id.to_string(), true).await?;
    let report = load(db, id).await?;
    let acl = Acl::load(db, actor).await?;
    Ok(active(db, actor).await? && report.authorized(&acl, actor))
}

pub async fn publish(
    db: &mut PgConnection,
    id: Uuid,
    now: Instant,
    artifact: Artifact,
) -> Result<Value> {
    media::record_blob(
        db,
        &artifact.digest,
        artifact.size,
        "text/csv; charset=utf-8",
        now,
    )
    .await?;
    let attachment = Uuid::new_v4();
    sqlx::query(
        "INSERT INTO attachment(id,digest,report_id,role,required,filename)
        VALUES ($1,$2,$3,'report',true,'holdings.csv')",
    )
    .bind(attachment)
    .bind(&artifact.digest)
    .bind(id)
    .execute(&mut *db)
    .await?;
    sqlx::query("UPDATE report SET state='ready',snapshot=($2::text)::pg_snapshot,as_of=$3,row_count=$4,result_digest=$5 WHERE id=$1")
        .bind(id).bind(artifact.snapshot).bind(artifact.cutoff).bind(artifact.row_count)
        .bind(&artifact.digest).execute(db).await?;
    Ok(json!({"attachmentId":attachment,"digest":artifact.digest}))
}
