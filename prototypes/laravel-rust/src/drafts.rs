use std::env;

use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection};
use uuid::Uuid;

use crate::{
    db::{self, Acl, Credentials, Resource, Scope},
    discovery::Discovery,
    error::{Error, Result},
    http::{self, Outcome, Receipt, Workflow},
    ledger::Plan,
    wire::{self, Input, Instant},
    worker::{self, Job},
};

#[derive(FromRow)]
pub struct Draft {
    id: Uuid,
    owner_id: Uuid,
    kind: String,
    input: Value,
    version: i64,
    removed: bool,
    event_id: Option<i64>,
}

impl Draft {
    fn command(&self) -> &'static str {
        wire::draft_command(&self.kind).expect("stored draft kind")
    }

    fn normalized_input(&self) -> Value {
        let mut input = self.input.clone();
        if let Some(evidence) = input.get_mut("evidence").and_then(Value::as_array_mut) {
            evidence.sort_by_key(|row| row.uuid("uploadId"));
        }
        input
    }

    fn data(&self, reading: bool) -> Value {
        let mut result = json!({"id":self.id,"kind":self.kind,"input":self.normalized_input(),"version":self.version,
            "status":if self.event_id.is_some() { "posted" } else { "draft" }});
        if reading {
            result["eventId"] = json!(self.event_id.map(|id| id.to_string()));
        }
        result
    }

    fn version(&self, expected: i64, editing: bool) -> Result<()> {
        if self.version != expected
            || self.removed
            || self.event_id.is_some()
            || (editing && self.version >= i64::from(i32::MAX))
        {
            return Err(Error::code("STALE_VERSION"));
        }
        Ok(())
    }
}

async fn kind(db: &mut PgConnection, id: Uuid) -> Result<Option<String>> {
    Ok(sqlx::query_scalar("SELECT kind FROM draft WHERE id=$1")
        .bind(id)
        .fetch_optional(db)
        .await?)
}

async fn load(db: &mut PgConnection, id: Uuid) -> Result<Draft> {
    sqlx::query_as("SELECT id,owner_id,kind,input,version,removed,event_id FROM draft WHERE id=$1")
        .bind(id)
        .fetch_optional(db)
        .await?
        .ok_or_else(|| Error::code("NOT_FOUND"))
}

async fn discover(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    command: &str,
    input: &Value,
) -> Result<Discovery> {
    let scope = Discovery::collect(db, acl, command, input, &json!({})).await?;
    scope.scope.check(db, acl, actor).await?;
    http::check_items(db, acl, &scope.scope).await?;
    Ok(scope)
}

pub async fn visible(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    id: Uuid,
    removed: bool,
) -> Result<(Draft, Discovery)> {
    let draft = load(db, id).await?;
    if draft.owner_id != actor || (draft.removed && !removed) {
        return Err(Error::code("NOT_FOUND"));
    }
    let resources = discover(db, acl, actor, draft.command(), &draft.input).await?;
    Ok((draft, resources))
}

pub async fn check_job_scope(db: &mut PgConnection, acl: &Acl, job: &Job) -> Result<()> {
    let id = job.payload.uuid("draftId");
    let draft = load(db, id).await?;
    if draft.owner_id != job.actor_id {
        return Err(Error::code("NOT_FOUND"));
    }
    if draft.removed {
        let scope: sqlx::types::Json<Scope> = sqlx::query_scalar(
            "SELECT targets FROM request_receipt
             WHERE actor_id=$1 AND command='POST /drafts/{id}/queue'
               AND response #>> '{data,jobId}'=$2
             ORDER BY request_key LIMIT 1",
        )
        .bind(job.actor_id)
        .bind(job.id.to_string())
        .fetch_optional(&mut *db)
        .await?
        .ok_or_else(|| Error::code("NOT_FOUND"))?;
        scope.check(db, acl, job.actor_id).await?;
        return http::check_items(db, acl, &scope).await;
    }
    discover(db, acl, job.actor_id, draft.command(), &draft.input).await?;
    Ok(())
}

pub async fn read(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<Value> {
    let (draft, _) = visible(db, acl, actor, id, false).await?;
    Ok(draft.data(true))
}

pub struct DraftUpdate {
    draft: Draft,
    prior_scope: Scope,
}

impl DraftUpdate {
    pub fn kind(&self) -> &str {
        &self.draft.kind
    }
}

pub async fn prepare_update(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    id: Uuid,
    receipt: Option<&Receipt>,
) -> Result<DraftUpdate> {
    guard(db, id).await?;
    let draft = load(db, id).await?;
    if draft.owner_id != actor {
        return Err(Error::code("NOT_FOUND"));
    }
    let prior_scope = if draft.removed {
        let receipt = receipt.ok_or_else(|| Error::code("NOT_FOUND"))?;
        if !receipt.targets.resources.iter().any(|resource| {
            resource.kind == "draft" && resource.id == id && resource.owner_id == actor
        }) {
            return Err(Error::code("NOT_FOUND"));
        }
        receipt.targets.check(db, acl, actor).await?;
        http::check_items(db, acl, &receipt.targets).await?;
        receipt.targets.0.clone()
    } else {
        discover(db, acl, actor, draft.command(), &draft.input)
            .await?
            .scope
    };
    Ok(DraftUpdate { draft, prior_scope })
}

fn stored_input(normalized: &Value, submitted: &Value) -> Value {
    let mut input = normalized.clone();
    // Stage 8 pointers use the submission order, while responses and digests
    // use the contract's canonical order.
    if let Some(evidence) = input.get_mut("evidence").and_then(Value::as_array_mut) {
        let indices: std::collections::BTreeMap<_, _> = submitted
            .array("evidence")
            .iter()
            .enumerate()
            .map(|(index, row)| (row.uuid("uploadId"), index))
            .collect();
        evidence.sort_by_key(|row| indices[&row.uuid("uploadId")]);
    }
    input
}

async fn guard(db: &mut PgConnection, id: Uuid) -> Result<()> {
    db::advisory(db, "draft", &id.to_string(), true).await?;
    sqlx::query("SELECT id FROM draft WHERE id=$1 FOR UPDATE")
        .bind(id)
        .execute(db)
        .await?;
    Ok(())
}

fn owned_scope(mut scope: Scope, id: Uuid, actor: Uuid) -> Scope {
    scope.resources.insert(Resource {
        kind: "draft".to_owned(),
        id,
        owner_id: actor,
    });
    scope
}

async fn audit(db: &mut PgConnection, draft: &Draft, now: Instant, action: &str) -> Result<()> {
    let information = json!({"version":draft.version,"inputDigest":wire::digest(&wire::canonical(&draft.normalized_input()))});
    sqlx::query("INSERT INTO audit(actor_id,at,object_type,object_key,action,evidence) VALUES ($1,$2,'draft',$3,$4,$5)")
        .bind(draft.owner_id).bind(now).bind(draft.id.to_string()).bind(action).bind(information).execute(db).await?;
    Ok(())
}

pub async fn mutate(
    db: &mut PgConnection,
    acl: &Acl,
    workflow: &mut Workflow<'_>,
    update: Option<DraftUpdate>,
) -> Result<Outcome> {
    let actor = workflow.actor;
    let input = workflow.input;
    let create = workflow.command == "POST /drafts";
    let edit = workflow.command == "PUT /drafts/{id}";
    let id = if create {
        input.uuid("id")
    } else {
        workflow.target.uuid("id")
    };
    if !edit {
        guard(db, id).await?;
    }
    let (mut draft, prior_scope) = if create {
        let prior = if kind(db, id).await?.is_some() {
            Some(visible(db, acl, actor, id, true).await?.1.scope)
        } else {
            None
        };
        (
            Draft {
                id,
                owner_id: actor,
                kind: input.text("kind").to_owned(),
                input: stored_input(&input["input"], &workflow.submitted["input"]),
                version: 1,
                removed: false,
                event_id: None,
            },
            prior,
        )
    } else if let Some(update) = update {
        (update.draft, Some(update.prior_scope))
    } else {
        let (draft, resources) = visible(db, acl, actor, id, workflow.receipt.is_some()).await?;
        (draft, Some(resources.scope))
    };
    let candidate = if edit { &input["input"] } else { &draft.input };
    let command = draft.command();
    let resources = discover(db, acl, actor, command, candidate).await?;
    if let Some(replay) = workflow.replay(db, acl).await? {
        return Ok(replay);
    }
    if !create {
        draft.version(
            input.integer("expectedVersion"),
            edit || workflow.command.starts_with("DELETE"),
        )?;
    }
    let resources = if create || edit || workflow.command.starts_with("DELETE") {
        resources
    } else {
        resources.lock(db, acl, command).await?;
        let checked = discover(db, acl, actor, command, candidate).await?;
        if checked != resources {
            return Err(Error::Rediscover);
        }
        checked
    };
    workflow.hooks.gate(db, 1).await?;
    let now = workflow.hooks.now();
    let mut scope = owned_scope(resources.scope.clone(), id, actor);
    if create || edit {
        if create && prior_scope.is_some() {
            return Err(Error::code("IDENTITY_CONFLICT"));
        }
        let current = Acl::load(db, actor).await?.allow_approval_mode();
        current.require(
            http::command_kind(command, candidate).1,
            &resources.business,
        )?;
        if create {
            sqlx::query("INSERT INTO draft(id,owner_id,kind,version,input) VALUES ($1,$2,$3,1,$4)")
                .bind(id)
                .bind(actor)
                .bind(&draft.kind)
                .bind(&draft.input)
                .execute(&mut *db)
                .await?;
            audit(db, &draft, now, "create").await?;
        } else {
            let previous = prior_scope.expect("edit has an existing draft");
            scope.place_ids.extend(previous.place_ids);
            scope.item_ids.extend(previous.item_ids);
            scope.upload_ids.extend(previous.upload_ids);
            draft.input = stored_input(candidate, &workflow.submitted["input"]);
            draft.version += 1;
            sqlx::query("UPDATE draft SET input=$2,version=$3 WHERE id=$1")
                .bind(id)
                .bind(&draft.input)
                .bind(draft.version)
                .execute(&mut *db)
                .await?;
            audit(db, &draft, now, "update").await?;
        }
        return Ok(Outcome::Posted(
            draft.data(false),
            if create { 201 } else { 200 },
            scope,
        ));
    }
    if workflow.command.starts_with("DELETE") {
        draft.version += 1;
        sqlx::query("UPDATE draft SET removed=true,version=$2 WHERE id=$1")
            .bind(id)
            .bind(draft.version)
            .execute(&mut *db)
            .await?;
        audit(db, &draft, now, "delete").await?;
        return Ok(Outcome::Posted(json!({"id":id,"removed":true}), 200, scope));
    }
    let acl = Acl::load(db, actor).await?;
    let plan = plan(db, &acl, &draft, &resources, now).await?;
    if workflow.command.ends_with("/queue") {
        plan.preflight(db).await?;
        let effect = format!("{}:{}", id, draft.version);
        let payload = json!({"draftId":id,"expectedVersion":draft.version,"requestKey":Uuid::new_v4(),
            "sessionDigest":workflow.credentials.session});
        let job: Option<i64> = sqlx::query_scalar("INSERT INTO outbox(topic,schema_version,effect_key,actor_id,payload,state,run_after)
            VALUES ('draft_post',1,$1,$2,$3,'ready',$4) ON CONFLICT(topic,effect_key) DO NOTHING RETURNING id")
            .bind(&effect).bind(actor).bind(payload).bind(now).fetch_optional(&mut *db).await?;
        let job = match job {
            Some(job) => job,
            None => {
                sqlx::query_scalar(
                    "SELECT id FROM outbox WHERE topic='draft_post' AND effect_key=$1",
                )
                .bind(effect)
                .fetch_one(&mut *db)
                .await?
            }
        };
        return Ok(Outcome::Posted(
            json!({"jobId":job.to_string(),"status":"queued"}),
            202,
            scope,
        ));
    }
    let value = post(db, &acl, &draft, &plan).await?;
    scope.attachment_ids.extend(
        value
            .array("attachmentIds")
            .iter()
            .filter_map(|v| wire::id(v.as_str()?)),
    );
    Ok(Outcome::Posted(value, 201, scope))
}

async fn plan(
    db: &mut PgConnection,
    acl: &Acl,
    draft: &Draft,
    resources: &Discovery,
    now: Instant,
) -> Result<Plan> {
    let command = draft.command();
    let mut plan = Plan::new(
        http::command_kind(command, &draft.input).0,
        draft.owner_id,
        now,
        now,
        &resources.business,
    );
    plan.workflow = json!({"draftId":draft.id,"draftVersion":draft.version,
        "inputDigest":wire::digest(&wire::canonical(&draft.normalized_input()))});
    http::ordinary_plan(db, acl, plan, &draft.input, &draft.input, command, None).await
}

async fn post(db: &mut PgConnection, acl: &Acl, draft: &Draft, plan: &Plan) -> Result<Value> {
    let result = plan.post(db, acl).await?;
    complete(db, draft, &result).await?;
    Ok(result)
}

async fn complete(db: &mut PgConnection, draft: &Draft, result: &Value) -> Result<()> {
    sqlx::query("UPDATE draft SET event_id=$2 WHERE id=$1")
        .bind(draft.id)
        .bind(result.event("eventId"))
        .execute(db)
        .await?;
    Ok(())
}

pub async fn queued(job: &Job, clock: &worker::Clock) -> Result<bool> {
    let id = job
        .payload
        .opt_uuid("draftId")
        .ok_or_else(|| Error::invalid("/draftId"))?;
    let key = job
        .payload
        .opt_uuid("requestKey")
        .ok_or_else(|| Error::invalid("/requestKey"))?;
    let credentials = Credentials::for_job(job.payload.text("sessionDigest").to_owned());
    let url = env::var("KUFANG_QUEUE_URL").map_err(|_| Error::code("INTERNAL"))?;
    let pool = db::connect(&url, "SET ROLE NONE;", 1).await?;
    let mut tx = pool.begin().await?;
    let actor = job.actor_id;
    db::lock_accounts(&mut tx, [(actor, false)]).await?;
    db::lock_session(&mut tx, &credentials.session, false).await?;
    db::verify_session(&mut tx, &credentials, clock.now(), actor, false).await?;
    let internal = "draft_post";
    db::advisory(
        &mut tx,
        "request-receipt",
        &format!("{actor}:{internal}:{key}"),
        true,
    )
    .await?;
    let acl = Acl::load(&mut tx, actor).await?;
    guard(&mut tx, id).await?;
    let draft = load(&mut tx, id).await?;
    if draft.owner_id != actor {
        return Err(Error::code("NOT_FOUND"));
    }
    if draft.removed {
        return Err(Error::code("STALE_VERSION"));
    }
    let resources = discover(&mut tx, &acl, actor, draft.command(), &draft.input).await?;
    draft.version(job.payload.integer("expectedVersion"), false)?;
    resources.lock(&mut tx, &acl, draft.command()).await?;
    let acl = Acl::load(&mut tx, actor).await?;
    let checked = discover(&mut tx, &acl, actor, draft.command(), &draft.input).await?;
    if checked != resources {
        return Err(Error::Rediscover);
    }
    let now = clock.now();
    let plan = plan(&mut tx, &acl, &draft, &resources, now).await?;
    let evidence = plan.guard_evidence(&mut tx).await?;
    if !worker::fence(&mut tx, job, clock.now()).await? {
        return Ok(false);
    }
    let value = plan.post_guarded(&mut tx, &acl, &evidence).await?;
    complete(&mut tx, &draft, &value).await?;
    let envelope = json!({"data":value});
    let digest = wire::request_digest(internal, &json!({"id":id}), &draft.normalized_input());
    let mut scope = owned_scope(resources.scope, id, actor);
    scope.attachment_ids.extend(
        value
            .array("attachmentIds")
            .iter()
            .filter_map(|v| wire::id(v.as_str()?)),
    );
    Receipt::save(
        &mut tx, actor, internal, key, &digest, scope, &envelope, 201,
    )
    .await?;
    worker::done(&mut tx, job, now, json!({"eventId":value["eventId"]})).await?;
    db::verify_session(&mut tx, &credentials, clock.now(), actor, false).await?;
    tx.commit().await?;
    Ok(true)
}
