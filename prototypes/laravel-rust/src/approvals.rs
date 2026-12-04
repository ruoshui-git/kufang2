use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection};
use uuid::Uuid;

use crate::{
    corrections,
    db::{self, Acl, Resource},
    discovery::Discovery,
    error::{Error, Result},
    http::{self, Outcome, Workflow},
    ledger::{self, Key, Plan},
    reports,
    wire::{self, Input, Instant},
    workflows,
};

#[derive(FromRow)]
struct Approval {
    id: Uuid,
    proposer_id: Uuid,
    command: String,
    input: Value,
    input_digest: String,
    basis: Value,
    basis_digest: String,
    event_id: Option<i64>,
}

pub async fn proposer(db: &mut PgConnection, id: Uuid) -> Result<Option<Uuid>> {
    Ok(
        sqlx::query_scalar("SELECT proposer_id FROM approval WHERE id=$1")
            .bind(id)
            .fetch_optional(db)
            .await?,
    )
}

async fn load(db: &mut PgConnection, id: Uuid) -> Result<Approval> {
    sqlx::query_as("SELECT id,proposer_id,command,input,input_digest::text,basis,basis_digest::text,event_id FROM approval WHERE id=$1")
        .bind(id).fetch_optional(db).await?.ok_or_else(|| Error::code("NOT_FOUND"))
}

struct Operation<'a> {
    route: &'static str,
    input: &'a Value,
    target: Value,
}

impl<'a> Operation<'a> {
    fn from_proposal(command: &str, input: &'a Value) -> Self {
        match command {
            "dispose" | "stock_loss" => Self {
                route: "POST /issues",
                input,
                target: json!({}),
            },
            "count_confirm" => Self {
                route: "POST /counts/{id}/confirm",
                input,
                target: json!({"id":input["countId"]}),
            },
            "correction" => Self {
                route: "POST /events/{E}/corrections",
                input: &input["correction"],
                target: json!({"E":input["originalId"]}),
            },
            _ => unreachable!("normalized proposal command"),
        }
    }

    fn count(&self) -> Option<Uuid> {
        self.target.opt_uuid("id")
    }

    async fn check_count_owner(&self, db: &mut PgConnection, proposer: Uuid) -> Result<()> {
        if let Some(count) = self.count() {
            workflows::require_count_owner(db, count, proposer).await?;
        }
        Ok(())
    }

    async fn discover(&self, db: &mut PgConnection, acl: &Acl, actor: Uuid) -> Result<Discovery> {
        let resources = Discovery::collect(db, acl, self.route, self.input, &self.target).await?;
        resources.scope.check(db, acl, actor).await?;
        http::check_items(db, acl, &resources.scope).await?;
        Ok(resources)
    }

    #[expect(
        clippy::too_many_arguments,
        reason = "approval uses the existing posting plan with pinned review time"
    )]
    async fn plan(
        &self,
        db: &mut PgConnection,
        acl: &Acl,
        actor: Uuid,
        now: Instant,
        resources: &Discovery,
        submitted: &Value,
        pinned: Option<(Instant, bool)>,
    ) -> Result<Plan> {
        match self.route {
            "POST /counts/{id}/confirm" => {
                workflows::confirm_plan(
                    db,
                    acl,
                    actor,
                    now,
                    self.target.uuid("id"),
                    self.input,
                    &resources.business,
                )
                .await
            }
            "POST /events/{E}/corrections" => {
                let kind = if self.input["mode"] == "reverse" {
                    "reverse"
                } else {
                    "correction"
                };
                let mut plan = Plan::new(kind, actor, now, now, &resources.business);
                plan.original = Some(self.target.event("E"));
                corrections::correction_plan(db, acl, plan, self.input, submitted, pinned).await
            }
            _ => {
                http::ordinary_plan(
                    db,
                    acl,
                    Plan::new("issue", actor, now, now, &resources.business),
                    self.input,
                    submitted,
                    self.route,
                    pinned,
                )
                .await
            }
        }
    }

    async fn explicit_backdate(&self, db: &mut PgConnection, now: Instant) -> Result<bool> {
        if let Some(count) = self.count() {
            return Ok(sqlx::query_scalar(
                "SELECT explicit_backdate FROM count_session WHERE id=$1",
            )
            .bind(count)
            .fetch_one(db)
            .await?);
        }
        Ok(db::effective(
            now,
            self.input.opt_text("effectiveAt").and_then(wire::instant),
        )?
        .1)
    }
}

async fn visible(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    proposal: &Approval,
) -> Result<Discovery> {
    let operation = Operation::from_proposal(&proposal.command, &proposal.input);
    operation
        .check_count_owner(db, proposal.proposer_id)
        .await?;
    let resources = operation.discover(db, acl, actor).await?;
    if actor != proposal.proposer_id && acl.require("approve", &resources.business).is_err() {
        return Err(Error::code("NOT_FOUND"));
    }
    Ok(resources)
}

pub async fn read(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<Value> {
    let approval = load(db, id).await?;
    visible(db, acl, actor, &approval).await?;
    Ok(
        json!({"id":id,"command":approval.command,"input":approval.input,
        "basisDigest":approval.basis_digest,"status":if approval.event_id.is_some() {"approved"} else {"pending"},
        "eventId":approval.event_id.map(|id|id.to_string())}),
    )
}

async fn guard(db: &mut PgConnection, id: Uuid, count: Option<Uuid>) -> Result<()> {
    if let Some(count) = count {
        db::advisory(db, "count", &count.to_string(), true).await?;
        sqlx::query("SELECT id FROM count_session WHERE id=$1 FOR UPDATE")
            .bind(count)
            .execute(&mut *db)
            .await?;
    }
    db::advisory(db, "approval", &id.to_string(), true).await?;
    sqlx::query("SELECT id FROM approval WHERE id=$1 FOR UPDATE")
        .bind(id)
        .execute(db)
        .await?;
    Ok(())
}

async fn basis_is_current(db: &mut PgConnection, acl: &Acl, basis: &Value) -> Result<bool> {
    if basis.array("scope").iter().any(|entry| {
        acl.places
            .get(&entry.uuid("placeId"))
            .is_none_or(|place| place.revision != entry.integer("revision"))
    }) {
        return Ok(false);
    }
    for expected in basis.array("holdingBasis") {
        let key = Key::from_input(&expected["key"]);
        let (qty, lot) = ledger::holding_basis_row(db, &key).await?;
        if expected["qty"] != wire::decimal(&qty) || expected["lotRevision"] != json!(lot) {
            return Ok(false);
        }
    }
    for expected in basis.array("loanBasis") {
        let trace = ledger::loan_trace(db, expected.uuid("loanAllocationId")).await?;
        if expected["remaining"] != wire::decimal(&trace.remaining) {
            return Ok(false);
        }
    }
    Ok(true)
}

pub async fn mutate(
    db: &mut PgConnection,
    acl: &Acl,
    workflow: &mut Workflow<'_>,
    locked_proposer: Option<Uuid>,
) -> Result<Outcome> {
    if workflow.command != "POST /approvals" {
        return approve(db, acl, workflow, locked_proposer).await;
    }
    let actor = workflow.actor;
    let id = workflow.input.uuid("id");
    let command = workflow.input.text("command");
    let input = &workflow.input["input"];
    let operation = Operation::from_proposal(command, input);
    operation.check_count_owner(db, actor).await?;
    guard(db, id, operation.count()).await?;
    let resources = operation.discover(db, acl, actor).await?;
    if let Some(replay) = workflow.replay(db, acl).await? {
        return Ok(replay);
    }
    if proposer(db, id).await?.is_some() {
        return Err(Error::code("IDENTITY_CONFLICT"));
    }
    resources.lock(db, acl, operation.route).await?;
    let acl = Acl::load(db, actor).await?.allow_approval_mode();
    if operation.discover(db, &acl, actor).await? != resources {
        return Err(Error::Rediscover);
    }
    workflow.hooks.gate(db, 1).await?;
    let now = workflow.hooks.now();
    let submitted = if command == "correction" {
        &workflow.submitted["input"]["correction"]
    } else {
        &workflow.submitted["input"]
    };
    let plan = operation
        .plan(db, &acl, actor, now, &resources, submitted, None)
        .await?;
    plan.preflight(db).await?;
    let explicit = operation.explicit_backdate(db, now).await?;
    let input_digest = wire::digest(&wire::canonical(&json!({"command":command,"input":input})));
    let basis = plan.approval_basis(db, &acl, &input_digest).await?;
    let digest = wire::digest(&wire::canonical(&basis));
    sqlx::query(
        "INSERT INTO approval(id,proposer_id,command,input,input_digest,basis,basis_digest)
        VALUES ($1,$2,$3,$4,$5,$6,$7)",
    )
    .bind(id)
    .bind(actor)
    .bind(command)
    .bind(input)
    .bind(&input_digest)
    .bind(basis)
    .bind(&digest)
    .execute(&mut *db)
    .await?;
    sqlx::query("INSERT INTO audit(actor_id,at,object_type,object_key,action,evidence) VALUES ($1,$2,'approval',$3,'propose',$4)")
        .bind(actor).bind(now).bind(id.to_string())
        .bind(json!({"explicitBackdate":explicit,"inputDigest":input_digest,"basisDigest":digest})).execute(db).await?;
    let mut scope = resources.scope;
    scope.resources.insert(Resource {
        kind: "approval".to_owned(),
        id,
        owner_id: actor,
    });
    Ok(Outcome::Posted(
        json!({"id":id,"basisDigest":digest,"status":"pending"}),
        201,
        scope,
    ))
}

async fn count_superseded(db: &mut PgConnection, id: Uuid) -> Result<bool> {
    // A confirmed count supersedes overlapping pending reviews at its
    // effective instant or earlier when it was outside their review snapshot.
    Ok(sqlx::query_scalar(
        "SELECT c.event_id IS NOT NULL OR EXISTS (
            SELECT 1 FROM count_scope observed
            JOIN count_scope overlap USING (place_id)
            JOIN count_session later ON later.id=overlap.count_id
            JOIN event e ON e.id=later.event_id
            WHERE observed.count_id=c.id AND e.effective_at>=c.observed_at
              AND NOT pg_visible_in_snapshot(e.record_tx,c.review_snapshot)
        ) FROM count_session c WHERE c.id=$1",
    )
    .bind(id)
    .fetch_one(db)
    .await?)
}

fn basis_error(error: Error) -> Error {
    match error {
        Error::Wire("RETRYABLE" | "INTERNAL", _) => error,
        Error::Wire(_, _) => Error::code("REVIEW_REQUIRED"),
        other => other,
    }
}

async fn approve(
    db: &mut PgConnection,
    acl: &Acl,
    workflow: &mut Workflow<'_>,
    locked_proposer: Option<Uuid>,
) -> Result<Outcome> {
    let actor = workflow.actor;
    let id = workflow.target.uuid("id");
    let tentative = load(db, id).await?;
    if locked_proposer != Some(tentative.proposer_id) {
        return Err(Error::Rediscover);
    }
    let count = Operation::from_proposal(&tentative.command, &tentative.input).count();
    guard(db, id, count).await?;
    let proposal = load(db, id).await?;
    let resources = visible(db, acl, actor, &proposal).await?;
    if let Some(replay) = workflow.replay(db, acl).await? {
        return Ok(replay);
    }
    if proposal.event_id.is_some() {
        return Err(Error::code("STALE_VERSION"));
    }
    if proposal.basis_digest != workflow.input["basisDigest"] {
        return Err(Error::at("REVIEW_REQUIRED", "/basisDigest"));
    }
    let operation = Operation::from_proposal(&proposal.command, &proposal.input);
    resources.lock(db, acl, operation.route).await?;
    let acl = Acl::load(db, actor).await?;
    if visible(db, &acl, actor, &proposal).await? != resources {
        return Err(Error::Rediscover);
    }
    workflow.hooks.gate(db, 1).await?;
    if let Some(count) = count
        && count_superseded(db, count).await?
    {
        return Err(Error::code("STALE_VERSION"));
    }
    if !basis_is_current(db, &acl, &proposal.basis)
        .await
        .map_err(basis_error)?
    {
        return Err(Error::code("REVIEW_REQUIRED"));
    }
    let proposer_acl = Acl::load(db, proposal.proposer_id)
        .await?
        .for_approval_basis();
    let explicit: bool = sqlx::query_scalar(
        "SELECT (evidence->>'explicitBackdate')::boolean FROM audit
        WHERE object_type='approval' AND object_key=$1 AND action='propose' ORDER BY id LIMIT 1",
    )
    .bind(id.to_string())
    .fetch_optional(&mut *db)
    .await?
    .unwrap_or(false);
    let effective =
        wire::instant(proposal.basis.text("effectiveAt")).expect("stored effective time");
    let mut plan = operation
        .plan(
            db,
            &proposer_acl,
            proposal.proposer_id,
            workflow.hooks.now(),
            &resources,
            operation.input,
            Some((effective, explicit)),
        )
        .await
        .map_err(basis_error)?;
    let basis = plan
        .approval_basis(db, &proposer_acl, &proposal.input_digest)
        .await
        .map_err(basis_error)?;
    if proposal.basis != basis {
        return Err(Error::code("REVIEW_REQUIRED"));
    }
    if actor == proposal.proposer_id || !reports::active(db, proposal.proposer_id).await? {
        return Err(Error::code("FORBIDDEN"));
    }
    if let Err(error) = operation
        .discover(db, &proposer_acl, proposal.proposer_id)
        .await
    {
        return Err(match error {
            Error::Wire("NOT_FOUND", _) => Error::code("FORBIDDEN"),
            other => other,
        });
    }
    proposer_acl.approval_capabilities_checked()?;
    plan.approver = Some(actor);
    plan.workflow = json!({"approvalId":proposal.id,"basisDigest":proposal.basis_digest,"inputDigest":proposal.input_digest});
    let posted = if let Some(count) = count {
        workflows::complete_count(db, &proposer_acl, count, &plan).await?
    } else {
        plan.post(db, &proposer_acl).await?
    };
    sqlx::query("UPDATE approval SET reviewer_id=$2,event_id=$3 WHERE id=$1")
        .bind(id)
        .bind(actor)
        .bind(posted.event("eventId"))
        .execute(db)
        .await?;
    let mut scope = resources.scope;
    scope.resources.insert(Resource {
        kind: "approval".to_owned(),
        id,
        owner_id: actor,
    });
    Ok(Outcome::Posted(posted, 201, scope))
}
