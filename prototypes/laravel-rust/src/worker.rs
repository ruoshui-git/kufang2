use std::{env, future::Future, time::Duration as Tick};

use chrono::{Duration, Utc};
use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection, PgPool};
use uuid::Uuid;

use crate::{
    db::{self, Acl},
    drafts,
    error::{Error, Result},
    media, reads,
    reports::{self, Artifact},
    wire::{self, Input, Instant},
};

const MAX_TRIES: i32 = 5;

#[derive(FromRow)]
pub struct Job {
    pub id: i64,
    pub topic: String,
    pub actor_id: Uuid,
    pub report_id: Option<Uuid>,
    pub event_id: Option<i64>,
    pub payload: Value,
    pub state: String,
    pub tries: i32,
    pub error_code: Option<String>,
    token: Option<Uuid>,
}

pub struct Clock(Option<Instant>);
impl Clock {
    pub fn now(&self) -> Instant {
        self.0.unwrap_or_else(|| {
            Instant::from_timestamp_micros(Utc::now().timestamp_micros()).unwrap()
        })
    }
}

async fn claim(pool: &PgPool, id: i64, now: Instant) -> Result<Option<Job>> {
    Ok(sqlx::query_as("WITH candidate AS (
        SELECT id FROM outbox WHERE id=$1 AND schema_version=1 AND topic IN('thumbnail','holdings_csv','draft_post')
        AND tries<$5 AND ((state='ready' AND run_after<=$2) OR (state='leased' AND lease_until<=$2))
        FOR UPDATE SKIP LOCKED)
        UPDATE outbox o SET state='leased',tries=o.tries+1,lease_token=$3,lease_until=$4
        FROM candidate WHERE o.id=candidate.id
        RETURNING o.id,topic,actor_id,report_id,event_id,payload,state,tries,error_code,lease_token AS token")
        .bind(id).bind(now).bind(Uuid::new_v4()).bind(now+Duration::seconds(60)).bind(MAX_TRIES)
        .fetch_optional(pool).await?)
}

async fn settle_exhausted(pool: &PgPool, id: i64, now: Instant) -> Result<bool> {
    let mut tx = pool.begin().await?;
    let Some(job): Option<Job> = sqlx::query_as(
        "SELECT id,topic,actor_id,report_id,event_id,payload,state,tries,error_code,lease_token AS token
         FROM outbox WHERE id=$1 AND schema_version=1 AND topic IN('thumbnail','holdings_csv','draft_post')
           AND tries>=$3 AND ((state='ready' AND run_after<=$2) OR (state='leased' AND lease_until<=$2))",
    )
    .bind(id).bind(now).bind(MAX_TRIES).fetch_optional(&mut *tx).await? else {
        return Ok(false);
    };
    let error = publication_error(&mut tx, &job, Error::code("RETRYABLE")).await?;
    let exhausted = sqlx::query_scalar::<_, i64>(
        "SELECT id FROM outbox WHERE id=$1 AND tries=$2
           AND ((state='ready' AND run_after<=$3) OR (state='leased' AND lease_until<=$3))
         FOR UPDATE SKIP LOCKED",
    )
    .bind(id)
    .bind(job.tries)
    .bind(now)
    .fetch_optional(&mut *tx)
    .await?;
    if exhausted.is_none() {
        return Ok(false);
    }
    if job.state == "ready" {
        // The canonical outbox guard requires the ready-to-leased transition.
        // Repair a previously exhausted ready row without another claim.
        sqlx::query("UPDATE outbox SET state='leased',lease_token=$2,lease_until=$3 WHERE id=$1")
            .bind(id)
            .bind(Uuid::new_v4())
            .bind(now)
            .execute(&mut *tx)
            .await?;
    }
    let terminal = failed(&mut tx, &job, now, error).await?;
    tx.commit().await?;
    Ok(terminal)
}

async fn prepare<T>(
    pool: &PgPool,
    job: &Job,
    clock: &Clock,
    work: impl Future<Output = Result<T>>,
) -> Result<Option<Result<T>>> {
    let period = Tick::from_secs(20);
    let mut heartbeat = tokio::time::interval_at(tokio::time::Instant::now() + period, period);
    tokio::pin!(work);
    loop {
        tokio::select! {
            prepared = &mut work => return Ok(Some(prepared)),
            _ = heartbeat.tick() => {
                let now = clock.now();
                let renewed = sqlx::query("UPDATE outbox SET lease_until=$3
                    WHERE id=$1 AND state='leased' AND lease_token=$2 AND lease_until>$4")
                    .bind(job.id).bind(job.token).bind(now+Duration::seconds(60)).bind(now)
                    .execute(pool).await?;
                if renewed.rows_affected() == 0 {
                    return Ok(None);
                }
            }
        }
    }
}

pub async fn fence(db: &mut PgConnection, job: &Job, now: Instant) -> Result<bool> {
    Ok(sqlx::query_scalar::<_, i64>(
        "SELECT id FROM outbox WHERE id=$1 AND state='leased'
        AND lease_token=$2 AND lease_until>$3 FOR UPDATE",
    )
    .bind(job.id)
    .bind(job.token)
    .bind(now)
    .fetch_optional(db)
    .await?
    .is_some())
}

pub async fn done(db: &mut PgConnection, job: &Job, now: Instant, outcome: Value) -> Result<()> {
    sqlx::query("INSERT INTO outbox_effect(outbox_id,completed_at,outcome) VALUES ($1,$2,$3)")
        .bind(job.id)
        .bind(now)
        .bind(outcome)
        .execute(&mut *db)
        .await?;
    sqlx::query("UPDATE outbox SET state='done',lease_token=NULL,lease_until=NULL WHERE id=$1")
        .bind(job.id)
        .execute(db)
        .await?;
    Ok(())
}

async fn failed(db: &mut PgConnection, job: &Job, now: Instant, error: Error) -> Result<bool> {
    let (code, permanent) = match error {
        Error::Wire("RETRYABLE", _) => ("RETRYABLE", false),
        Error::Wire(code, _) => (code, true),
        _ => ("RETRYABLE", false),
    };
    let terminal = permanent || job.tries >= MAX_TRIES;
    if !terminal {
        let delay = 1_i64 << (job.tries - 1);
        sqlx::query("UPDATE outbox SET state='ready',run_after=$2,lease_token=NULL,lease_until=NULL WHERE id=$1")
            .bind(job.id).bind(now+Duration::seconds(delay)).execute(db).await?;
    } else {
        if let Some(report) = job.report_id {
            sqlx::query("UPDATE report SET state='failed' WHERE id=$1 AND state='queued'")
                .bind(report)
                .execute(&mut *db)
                .await?;
        }
        sqlx::query("UPDATE outbox SET state='failed',error_code=$2,lease_token=NULL,lease_until=NULL WHERE id=$1")
            .bind(job.id).bind(code).execute(db).await?;
    }
    Ok(terminal)
}

pub async fn read(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: i64) -> Result<Value> {
    let job: Job = sqlx::query_as("SELECT id,topic,actor_id,report_id,event_id,payload,state,tries,error_code,lease_token AS token
        FROM outbox WHERE id=$1 AND actor_id=$2").bind(id).bind(actor)
        .fetch_optional(&mut *db).await?.ok_or_else(|| Error::code("NOT_FOUND"))?;
    if let Some(report) = job.report_id {
        reports::visible(db, acl, actor, report).await?;
    }
    if let Some(event) = job.event_id {
        reads::event_scope(db, acl, event).await?;
    }
    if job.topic == "draft_post" {
        drafts::check_job_scope(db, acl, &job).await?;
    }
    let event: Option<String> = sqlx::query_scalar(
        "SELECT outcome->>'eventId' FROM outbox_effect
        WHERE outbox_id=$1 AND outcome ? 'eventId'",
    )
    .bind(id)
    .fetch_optional(db)
    .await?;
    Ok(
        json!({"id":id.to_string(),"status":job.state,"eventId":event.or(job.event_id.map(|id|id.to_string())),
        "errorCode":job.error_code}),
    )
}

struct Thumbnail {
    original: String,
    digest: String,
    size: i64,
    content_type: String,
}

async fn thumbnail(pool: &PgPool, job: &Job) -> Result<Thumbnail> {
    let original = job
        .payload
        .opt_text("originalDigest")
        .filter(|digest| media::valid_digest(digest))
        .ok_or_else(|| Error::code("INVALID_FIELD"))?;
    let (length, content_type): (i64, String) =
        sqlx::query_as("SELECT byte_length,media_type FROM blob WHERE digest=$1")
            .bind(original)
            .fetch_optional(pool)
            .await?
            .ok_or_else(|| Error::code("FILE_REQUIRED"))?;
    media::bytes(original, length).await?;
    let (digest, size) = media::thumbnail(original, &content_type).await?;
    Ok(Thumbnail {
        original: original.to_owned(),
        digest,
        size,
        content_type,
    })
}

pub async fn once(args: &[String], hooks: bool) -> Result<()> {
    let id = args
        .first()
        .filter(|_| args.len() == 1)
        .and_then(|text| wire::event_id(text))
        .ok_or_else(|| Error::invalid("/jobId"))?;
    let clock = env::var("P3B_WORKER_CLOCK")
        .ok()
        .filter(|time| !time.is_empty() && hooks)
        .map(|time| wire::instant(&time).ok_or_else(|| Error::invalid("/P3B_WORKER_CLOCK")))
        .transpose()?;
    let clock = Clock(clock);
    let fault = hooks && env::var("P3B_WORKER_FAULT").as_deref() == Ok("transient-before-publish");
    let before = db::env_gate(hooks, "P3B_WORKER_GATE_BEFORE_PUBLISH")?;
    let after = db::env_gate(hooks, "P3B_WORKER_GATE_AFTER_COMMIT")?;

    let url = env::var("KUFANG_WORKER_URL").map_err(|_| Error::code("INTERNAL"))?;
    let pool = db::connect(&url, "SET ROLE kufang_worker;", 2).await?;
    let committed = if let Some(job) = claim(&pool, id, clock.now()).await? {
        match run(&pool, &job, &clock, before, fault).await {
            Ok(committed) => committed,
            Err(error) => record_failure(&pool, &job, &clock, error).await?,
        }
    } else {
        settle_exhausted(&pool, id, clock.now()).await?
    };
    if committed && let Some(key) = after {
        db::pause(&pool, key).await?;
    }
    Ok(())
}

async fn run(
    pool: &PgPool,
    job: &Job,
    clock: &Clock,
    before: Option<i32>,
    fault: bool,
) -> Result<bool> {
    let artifact = match job.topic.as_str() {
        "holdings_csv" => {
            let report = job.report_id.ok_or_else(|| Error::code("INTERNAL"))?;
            prepare(pool, job, clock, async {
                Ok(Publication::Report(
                    report,
                    reports::generate(pool, report, job.actor_id, clock.now()).await?,
                ))
            })
            .await?
        }
        "thumbnail" => {
            prepare(pool, job, clock, async {
                Ok(Publication::Thumbnail(thumbnail(pool, job).await?))
            })
            .await?
        }
        "draft_post" => {
            before_publish(pool, before, fault).await?;
            return drafts::queued(job, clock).await;
        }
        _ => unreachable!("claim filters worker topics"),
    };
    let Some(artifact) = artifact else {
        return Ok(false);
    };
    let artifact = artifact?;
    before_publish(pool, before, fault).await?;
    let mut tx = pool.begin().await?;
    match artifact.publish(&mut tx, job, clock).await {
        Ok(committed) => {
            tx.commit().await?;
            Ok(committed)
        }
        Err(error) => {
            tx.rollback().await?;
            Err(error)
        }
    }
}

async fn before_publish(pool: &PgPool, gate: Option<i32>, fault: bool) -> Result<()> {
    if let Some(key) = gate {
        db::pause(pool, key).await?;
    }
    if fault {
        return Err(Error::code("RETRYABLE"));
    }
    Ok(())
}

async fn record_failure(pool: &PgPool, job: &Job, clock: &Clock, error: Error) -> Result<bool> {
    let mut tx = pool.begin().await?;
    let error = publication_error(&mut tx, job, error).await?;
    let now = clock.now();
    if !fence(&mut tx, job, now).await? {
        return Ok(false);
    }
    let terminal = failed(&mut tx, job, now, error).await?;
    tx.commit().await?;
    Ok(terminal)
}

async fn publication_error(db: &mut PgConnection, job: &Job, error: Error) -> Result<Error> {
    // Keep the account and report guards ahead of the outbox row.
    if let Some(id) = job.report_id
        && !reports::guard(db, job.actor_id, id).await?
    {
        return Ok(Error::code("FORBIDDEN"));
    }
    Ok(error)
}

enum Publication {
    Report(Uuid, Artifact),
    Thumbnail(Thumbnail),
}

impl Publication {
    async fn publish(self, db: &mut PgConnection, job: &Job, clock: &Clock) -> Result<bool> {
        match &self {
            Self::Report(id, artifact) => {
                if !reports::guard(db, job.actor_id, *id).await? {
                    return Err(Error::code("FORBIDDEN"));
                }
                db::advisory(db, "blob", &artifact.digest, true).await?;
            }
            Self::Thumbnail(artifact) => {
                let mut digests = [artifact.original.as_str(), artifact.digest.as_str()];
                digests.sort_unstable();
                for digest in digests {
                    db::advisory(db, "blob", digest, true).await?;
                }
            }
        }
        let now = clock.now();
        if !fence(db, job, now).await? {
            return Ok(false);
        }
        let outcome = match self {
            Self::Report(id, artifact) => reports::publish(db, id, now, artifact).await?,
            Self::Thumbnail(artifact) => {
                media::record_blob(
                    db,
                    &artifact.digest,
                    artifact.size,
                    &artifact.content_type,
                    now,
                )
                .await?;
                sqlx::query(
                    "INSERT INTO derivative(original_digest,profile,digest) VALUES ($1,$2,$3)
                    ON CONFLICT(original_digest,profile) DO NOTHING",
                )
                .bind(&artifact.original)
                .bind(media::PROFILE)
                .bind(&artifact.digest)
                .execute(&mut *db)
                .await?;
                json!({"digest":artifact.digest,"profile":media::PROFILE})
            }
        };
        done(db, job, now, outcome).await?;
        Ok(true)
    }
}
