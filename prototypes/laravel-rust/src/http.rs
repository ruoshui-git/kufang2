use axum::{
    Json,
    body::{Body, to_bytes},
    extract::Request,
    http::{HeaderMap, HeaderValue, StatusCode, header},
    response::{IntoResponse, Response},
};
use laravel::routing::Router;
use serde_json::{Value, json};
use sqlx::{Acquire, PgConnection, PgPool};
use uuid::Uuid;

use crate::{
    approvals, auth, catalog, corrections,
    db::{self, Acl, Credentials, Hooks, Resource, Scope},
    discovery::Discovery,
    drafts,
    error::{Error, Result},
    ledger::{self, Plan},
    media, reads, reports,
    wire::{self, Input, Instant},
    worker, workflows,
};

const BODY_LIMIT: usize = 16 * 1024 * 1024;

#[derive(Clone)]
pub struct State {
    pub pool: PgPool,
    pub hooks: bool,
    pub cursor_key: [u8; 32],
}

pub(crate) const MUTATIONS: &[&str] = &[
    "POST /items",
    "PUT /items/{id}",
    "POST /lots",
    "PUT /lots/{id}",
    "POST /units/tracked",
    "PUT /admin/grants",
    "POST /places/{id}/retire",
    "POST /receipts",
    "POST /issues",
    "POST /transfers",
    "POST /loans",
    "POST /settlements",
    "POST /damage",
    "POST /repairs",
    "POST /events/{E}/corrections",
    "POST /custody-recoveries",
    "POST /counts",
    "POST /counts/{id}/confirm",
    "POST /openings/replace",
    "POST /rooms/{id}/go-live",
    "POST /drafts",
    "PUT /drafts/{id}",
    "DELETE /drafts/{id}",
    "POST /drafts/{id}/confirm",
    "POST /drafts/{id}/queue",
    "POST /approvals",
    "POST /approvals/{id}/approve",
    "POST /reports",
];

const READS: &[&str] = &[
    "/session",
    "/items/{id}",
    "/places/{id}",
    "/scan",
    "/events/{E}",
    "/loans/{E}",
    "/holdings",
    "/balances",
    "/fefo",
    "/losses",
    "/counts/{id}",
    "/drafts/{id}",
    "/approvals/{id}",
    "/reports/{id}",
    "/jobs/{E}",
    "/attachments/{id}/original",
    "/attachments/{id}/thumbnail",
];

pub fn routes(router: &mut Router, state: State) {
    router.prefix("/api/v1").group(|router| {
        for &command in MUTATIONS {
            let (method, path) = command.split_once(' ').unwrap();
            let state = state.clone();
            let handler = move |request: Request| {
                let state = state.clone();
                async move { respond(mutate(&state, command, request).await) }
            };
            match method {
                "POST" => {
                    router.post(path, handler);
                }
                "DELETE" => {
                    router.delete(path, handler);
                }
                _ => {
                    router.put(path, handler);
                }
            }
        }
        let login_state = state.clone();
        router.post("/session", move |request: Request| {
            let state = login_state.clone();
            async move { respond(auth::login(&state, request).await) }
        });
        let logout_state = state.clone();
        router.delete("/session", move |request: Request| {
            let state = logout_state.clone();
            async move { respond(auth::logout(&state, request).await) }
        });
        let upload_state = state.clone();
        router.post("/uploads", move |request: Request| {
            let state = upload_state.clone();
            async move { respond(media::upload(&state, request).await) }
        });
        for &path in READS {
            let state = state.clone();
            router.get(path, move |request: Request| {
                let state = state.clone();
                async move { respond(read(&state, path, request).await) }
            });
        }
        router.fallback(|| async { Error::code("NOT_FOUND").into_response() });
    });
}

pub fn respond(result: Result<Response>) -> Response {
    let mut response = result.unwrap_or_else(IntoResponse::into_response);
    response.headers_mut().insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("private, no-store"),
    );
    response
}

pub fn response(status: u16, body: Value, replayed: bool) -> Response {
    let mut response = (
        StatusCode::from_u16(status).expect("stored status"),
        Json(body),
    )
        .into_response();
    if replayed {
        response
            .headers_mut()
            .insert("Idempotency-Replayed", HeaderValue::from_static("true"));
    }
    response
}

fn target(template: &str, path: &str) -> Result<Value> {
    let mut target = json!({});
    for (part, actual) in template
        .split('/')
        .zip(path.trim_start_matches("/api/v1").split('/'))
    {
        match part {
            "{id}" => {
                target["id"] = json!(wire::id(actual).ok_or_else(|| Error::invalid("/id"))?);
            }
            "{E}" => {
                wire::event_id(actual).ok_or_else(|| Error::invalid("/E"))?;
                target["E"] = json!(actual);
            }
            _ => (),
        }
    }
    Ok(target)
}

async fn read(state: &State, route: &str, request: Request) -> Result<Response> {
    let (parts, _) = request.into_parts();
    let mut tx = state.pool.begin().await?;
    sqlx::query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY")
        .execute(&mut *tx)
        .await?;
    let hooks = Hooks::parse(&parts.headers, state.hooks)?;
    let credentials = Credentials::extract(&parts.headers)?;
    let principal = db::authenticate(&mut tx, &credentials, hooks.now(), false, None).await?;
    let acl = Acl::load(&mut tx, principal.id).await?;
    hooks.read_snapshot(&mut tx).await?;
    if matches!(
        route,
        "/attachments/{id}/original" | "/attachments/{id}/thumbnail"
    ) {
        let id = target(route, parts.uri.path())?.uuid("id");
        return media::delivery(
            &mut tx,
            &acl,
            principal.id,
            id,
            route.ends_with("/thumbnail"),
        )
        .await;
    }
    let value = read_data(
        &mut tx,
        state,
        &acl,
        &principal,
        hooks.now(),
        route,
        parts.uri.path(),
        parts.uri.query(),
    )
    .await?;
    tx.commit().await?;
    Ok(response(200, json!({"data":value}), false))
}

#[expect(
    clippy::too_many_arguments,
    reason = "API and page share the same guarded read service"
)]
pub async fn read_data(
    tx: &mut PgConnection,
    state: &State,
    acl: &Acl,
    actor: &db::Principal,
    now: Instant,
    route: &str,
    path: &str,
    query: Option<&str>,
) -> Result<Value> {
    let target = target(route, path)?;
    let params = reads::parameters(route, query)?;
    let value = match route {
        "/session" => auth::session_data(actor),
        "/items/{id}" => {
            catalog::visible_item(&mut *tx, acl, target.uuid("id"))
                .await?
                .response(&mut *tx)
                .await?
        }
        "/places/{id}" => acl.read_place(target.uuid("id"))?.wire(),
        "/scan" => {
            let code = params
                .get("code")
                .filter(|s| !s.is_empty() && !s.contains('\0'))
                .ok_or_else(|| Error::invalid("/code"))?;
            if params.len() != 1 {
                return Err(Error::invalid(""));
            }
            catalog::scan(&mut *tx, acl, code).await?
        }
        "/events/{E}" => reads::event(&mut *tx, acl, target.event("E")).await?,
        "/loans/{E}" => reads::loan(&mut *tx, acl, target.event("E"), now).await?,
        "/holdings" | "/fefo" => {
            reads::browse(
                &mut *tx,
                acl,
                actor.id,
                now,
                &params,
                &state.cursor_key,
                route == "/fefo",
            )
            .await?
        }
        "/balances" => reads::balances(&mut *tx, acl, now, &params).await?,
        "/losses" => reads::losses(&mut *tx, acl, now, &params).await?,
        "/counts/{id}" => workflows::read_count(&mut *tx, acl, actor.id, target.uuid("id")).await?,
        "/drafts/{id}" => drafts::read(&mut *tx, acl, actor.id, target.uuid("id")).await?,
        "/approvals/{id}" => approvals::read(&mut *tx, acl, actor.id, target.uuid("id")).await?,
        "/reports/{id}" => reports::read(&mut *tx, acl, actor.id, target.uuid("id")).await?,
        "/jobs/{E}" => worker::read(&mut *tx, acl, actor.id, target.event("E")).await?,
        _ => unreachable!(),
    };
    Ok(value)
}

struct Mutation {
    command: &'static str,
    path: String,
    parsed: wire::Parsed,
    headers: HeaderMap,
    credentials: Credentials,
    hooks: Hooks,
}

async fn mutate(state: &State, command: &'static str, request: Request) -> Result<Response> {
    let (parts, body) = request.into_parts();
    json_transport(&parts.headers)?;
    let parsed = wire::parse(&read_body(body).await?)?;
    let credentials = Credentials::extract(&parts.headers)?;
    let hooks = Hooks::parse(&parts.headers, state.hooks)?;
    let mutation = Mutation {
        command,
        path: parts.uri.path().to_owned(),
        headers: parts.headers,
        parsed,
        credentials,
        hooks,
    };
    for attempt in 0..3 {
        let result = mutation.run(&state.pool, attempt).await;
        if !result.as_ref().is_err_and(Error::retry) || attempt == 2 {
            return result;
        }
    }
    unreachable!()
}

pub fn json_transport(headers: &HeaderMap) -> Result<()> {
    let good_media = headers.get_all(header::CONTENT_TYPE).iter().count() == 1
        && headers
            .get(header::CONTENT_TYPE)
            .and_then(|v| v.to_str().ok())
            .is_some_and(|s| {
                let mut parts = s.split(';');
                parts
                    .next()
                    .is_some_and(|m| m.trim().eq_ignore_ascii_case("application/json"))
                    && parts.all(|param| param.trim().eq_ignore_ascii_case("charset=utf-8"))
            });
    if !good_media {
        return Err(Error::code("UNSUPPORTED_MEDIA"));
    }
    if headers
        .get(header::CONTENT_LENGTH)
        .and_then(|length| length.to_str().ok()?.parse::<u64>().ok())
        .is_some_and(|length| length > BODY_LIMIT as u64)
    {
        return Err(Error::code("LIMIT"));
    }
    Ok(())
}

pub async fn read_body(body: Body) -> Result<axum::body::Bytes> {
    to_bytes(body, BODY_LIMIT).await.map_err(|error| {
        if std::error::Error::source(&error)
            .is_some_and(|err| err.is::<http_body_util::LengthLimitError>())
        {
            Error::code("LIMIT")
        } else {
            Error::code("BAD_JSON")
        }
    })
}

#[derive(sqlx::FromRow)]
pub struct Receipt {
    digest: String,
    pub targets: sqlx::types::Json<Scope>,
    response: Value,
    http_status: i16,
}

impl Receipt {
    pub async fn load(
        db: &mut PgConnection,
        actor: Uuid,
        command: &str,
        key: Uuid,
    ) -> Result<Option<Self>> {
        Ok(sqlx::query_as(
            "SELECT digest::text,targets,response,http_status
            FROM request_receipt WHERE actor_id=$1 AND command=$2 AND request_key=$3",
        )
        .bind(actor)
        .bind(command)
        .bind(key)
        .fetch_optional(db)
        .await?)
    }

    #[expect(clippy::too_many_arguments, reason = "immutable receipt fields")]
    pub async fn save(
        db: &mut PgConnection,
        actor: Uuid,
        command: &str,
        key: Uuid,
        digest: &str,
        scope: Scope,
        envelope: &Value,
        status: u16,
    ) -> Result<()> {
        sqlx::query("INSERT INTO request_receipt (actor_id,command,request_key,digest,targets,response,http_status)
            VALUES ($1,$2,$3,$4,$5,$6,$7)").bind(actor).bind(command).bind(key).bind(digest)
            .bind(sqlx::types::Json(scope)).bind(envelope).bind(status as i16).execute(db).await?;
        Ok(())
    }

    pub fn replay(self, digest: &str) -> Result<Response> {
        if self.digest != digest {
            return Err(Error::code("KEY_CONFLICT"));
        }
        Ok(response(self.http_status as u16, self.response, true))
    }
}

pub fn request_key(headers: &HeaderMap) -> Result<Uuid> {
    let mut keys = headers.get_all("Idempotency-Key").iter();
    let key = keys
        .next()
        .and_then(|header| header.to_str().ok())
        .and_then(wire::id);
    key.filter(|_| keys.next().is_none())
        .ok_or_else(|| Error::invalid("/Idempotency-Key"))
}

pub struct Workflow<'a> {
    pub command: &'static str,
    pub actor: Uuid,
    pub digest: &'a str,
    pub input: &'a Value,
    pub submitted: &'a Value,
    pub target: &'a Value,
    pub credentials: &'a Credentials,
    pub hooks: &'a Hooks,
    pub receipt: Option<Receipt>,
}

pub enum Outcome {
    Posted(Value, u16, Scope),
    Replay(Response),
}

impl Workflow<'_> {
    pub async fn replay(&mut self, db: &mut PgConnection, acl: &Acl) -> Result<Option<Outcome>> {
        let Some(receipt) = self.receipt.take() else {
            return Ok(None);
        };
        receipt.targets.check(db, acl, self.actor).await?;
        check_items(db, acl, &receipt.targets).await?;
        Ok(Some(Outcome::Replay(receipt.replay(self.digest)?)))
    }
}

impl Mutation {
    async fn run(&self, pool: &PgPool, attempt: usize) -> Result<Response> {
        let mut conn = pool.acquire().await?;
        let mut tx = conn.begin().await?;
        sqlx::raw_sql("SET TRANSACTION ISOLATION LEVEL READ COMMITTED; SET LOCAL lock_timeout='15s'; SET LOCAL statement_timeout='30s'")
            .execute(&mut *tx).await?;
        let account_update = (self.command == "PUT /admin/grants")
            .then(|| self.parsed.value.opt_uuid("accountId"))
            .flatten();
        let candidate = target(self.command.split_once(' ').unwrap().1, &self.path);
        let approval_proposer = if self.command == "POST /approvals/{id}/approve"
            && let Ok(target) = &candidate
        {
            approvals::proposer(&mut tx, target.uuid("id")).await?
        } else {
            None
        };
        let actor = db::session_account(&mut tx, &self.credentials.session)
            .await?
            .ok_or_else(|| Error::code("UNAUTHENTICATED"))?;
        self.hooks.gate(&mut tx, 5).await?;
        db::lock_accounts(
            &mut tx,
            [(actor, false)]
                .into_iter()
                .chain(account_update.map(|id| (id, true)))
                .chain(approval_proposer.map(|id| (id, false))),
        )
        .await?;
        db::lock_session(&mut tx, &self.credentials.session, false).await?;
        db::verify_session(&mut tx, &self.credentials, self.hooks.now(), actor, true).await?;
        let mut input = wire::normalize(self.command, self.parsed.clone())?;
        let target = candidate?;
        let edit_draft = self.command == "PUT /drafts/{id}";
        let key = if edit_draft {
            request_key(&self.headers).map_err(|_| Error::code("INVALID_FIELD"))?
        } else {
            request_key(&self.headers)?
        };
        db::advisory(
            &mut tx,
            "request-receipt",
            &format!("{actor}:{}:{key}", self.command),
            true,
        )
        .await?;
        self.hooks.gate(&mut tx, 0).await?;
        let mut acl = Acl::load(&mut tx, actor).await?;
        let receipt = Receipt::load(&mut tx, actor, self.command, key).await?;
        let update = if edit_draft {
            let update =
                drafts::prepare_update(&mut tx, &acl, actor, target.uuid("id"), receipt.as_ref())
                    .await?;
            input = wire::normalize_nested(self.command, self.parsed.clone(), Some(update.kind()))?;
            Some(update)
        } else {
            None
        };
        let digest = wire::request_digest(self.command, &target, &input);
        if self.command.contains("/drafts")
            || self.command.contains("/approvals")
            || self.command == "POST /reports"
        {
            let mut workflow = Workflow {
                command: self.command,
                actor,
                digest: &digest,
                input: &input,
                submitted: &self.parsed.value,
                target: &target,
                credentials: &self.credentials,
                hooks: &self.hooks,
                receipt,
            };
            let outcome = if self.command.contains("/drafts") {
                drafts::mutate(&mut tx, &acl, &mut workflow, update).await?
            } else if self.command.contains("/approvals") {
                approvals::mutate(&mut tx, &acl, &mut workflow, approval_proposer).await?
            } else {
                let mut scope =
                    reports::references(&mut tx, &acl, actor, &input["filters"]).await?;
                if let Some(replay) = workflow.replay(&mut tx, &acl).await? {
                    replay
                } else {
                    self.hooks.gate(&mut tx, 1).await?;
                    let value = reports::request(
                        &mut tx,
                        &acl,
                        actor,
                        self.hooks.now(),
                        &input["filters"],
                        &mut scope,
                    )
                    .await?;
                    Outcome::Posted(value, 202, scope)
                }
            };
            return match outcome {
                Outcome::Replay(response) => {
                    db::verify_session(&mut tx, &self.credentials, self.hooks.now(), actor, false)
                        .await?;
                    tx.commit().await?;
                    Ok(response)
                }
                Outcome::Posted(value, status, mut scope) => {
                    scope.attachment_ids.extend(
                        value
                            .array("attachmentIds")
                            .iter()
                            .filter_map(|v| wire::id(v.as_str()?)),
                    );
                    let envelope = json!({"data":value});
                    Receipt::save(
                        &mut tx,
                        actor,
                        self.command,
                        key,
                        &digest,
                        scope,
                        &envelope,
                        status,
                    )
                    .await?;
                    self.hooks.before_commit(&mut tx, attempt).await?;
                    db::verify_session(&mut tx, &self.credentials, self.hooks.now(), actor, false)
                        .await?;
                    tx.commit().await?;
                    drop(conn);
                    self.hooks.after_commit(pool).await?;
                    Ok(response(status, envelope, false))
                }
            };
        }
        if self.command == "POST /counts/{id}/confirm" {
            workflows::require_count_owner(&mut tx, target.uuid("id"), actor).await?;
        }
        if matches!(self.command, "POST /counts" | "POST /counts/{id}/confirm") && receipt.is_none()
        {
            let id = input.opt_uuid("id").unwrap_or_else(|| target.uuid("id"));
            db::advisory(&mut tx, "count", &id.to_string(), true).await?;
        }
        let mut resources =
            Discovery::collect(&mut tx, &acl, self.command, &input, &target).await?;
        resources.scope.check(&mut tx, &acl, actor).await?;
        check_items(&mut tx, &acl, &resources.scope).await?;
        if let Some(receipt) = receipt {
            receipt.targets.check(&mut tx, &acl, actor).await?;
            check_items(&mut tx, &acl, &receipt.targets).await?;
            let stable_place = match self.command {
                "POST /openings/replace" => receipt.response["data"].opt_uuid("roomId"),
                "POST /rooms/{id}/go-live" | "POST /places/{id}/retire" => {
                    receipt.response["data"].opt_uuid("id")
                }
                _ => None,
            };
            if let Some(place) = stable_place {
                acl.visible_place(place)?;
            }
            if self.command == "POST /counts/{id}/confirm"
                && !receipt.targets.resources.iter().any(|r| r.kind == "count")
            {
                // Receipts written before ownership was enforced identify the
                // original count through its confirmation event.
                let owned: bool = sqlx::query_scalar(
                    "SELECT EXISTS(SELECT 1 FROM count_session WHERE event_id=$1 AND actor_id=$2)",
                )
                .bind(receipt.response["data"].event("eventId"))
                .bind(actor)
                .fetch_one(&mut *tx)
                .await?;
                if !owned {
                    return Err(Error::code("NOT_FOUND"));
                }
            }
            if self.command == "POST /events/{E}/corrections" {
                let event = receipt.response["data"].event("eventId");
                reads::event_scope(&mut tx, &acl, event).await?;
            }
            if self.command == "POST /custody-recoveries" {
                let event = receipt.response["data"].event("eventId");
                let unit = sqlx::query_scalar::<_, Uuid>(
                    "SELECT tracked_unit_id FROM custody_recovery WHERE event_id=$1",
                )
                .bind(event)
                .fetch_optional(&mut *tx)
                .await?
                .ok_or_else(|| Error::code("NOT_FOUND"))?;
                if !catalog::unit_visible(&mut tx, &acl, unit).await? {
                    return Err(Error::code("NOT_FOUND"));
                }
            }
            let replay = receipt.replay(&digest)?;
            db::verify_session(&mut tx, &self.credentials, self.hooks.now(), actor, false).await?;
            tx.commit().await?;
            return Ok(replay);
        }
        if self.command == "POST /counts/{id}/confirm" {
            sqlx::query("SELECT id FROM count_session WHERE id=$1 FOR UPDATE")
                .bind(target.uuid("id"))
                .execute(&mut *tx)
                .await?;
        }
        resources.lock(&mut tx, &acl, self.command).await?;
        acl = Acl::load(&mut tx, actor).await?;
        let checked = Discovery::collect(&mut tx, &acl, self.command, &input, &target).await?;
        if resources != checked {
            return Err(Error::Rediscover);
        }
        resources.scope.check(&mut tx, &acl, actor).await?;
        check_items(&mut tx, &acl, &resources.scope).await?;
        self.hooks.gate(&mut tx, 1).await?;
        let now = self.hooks.now();

        let value = dispatch(
            &mut tx,
            &acl,
            actor,
            now,
            self.command,
            &input,
            &self.parsed.value,
            &target,
            &resources,
        )
        .await?;
        let status = if matches!(
            self.command,
            "POST /rooms/{id}/go-live" | "POST /places/{id}/retire"
        ) || self.command.starts_with("PUT ")
        {
            200
        } else {
            201
        };
        if self.command == "POST /items" {
            resources.scope.item_ids.insert(input.uuid("id"));
        }
        let count = match self.command {
            "POST /counts" => Some(input.uuid("id")),
            "POST /counts/{id}/confirm" => Some(target.uuid("id")),
            _ => None,
        };
        if let Some(id) = count {
            resources.scope.resources.insert(Resource {
                kind: "count".to_owned(),
                id,
                owner_id: actor,
            });
        }
        resources.scope.attachment_ids.extend(
            value
                .array("attachmentIds")
                .iter()
                .filter_map(|v| wire::id(v.as_str()?)),
        );
        let envelope = json!({"data":value});
        Receipt::save(
            &mut tx,
            actor,
            self.command,
            key,
            &digest,
            resources.scope,
            &envelope,
            status,
        )
        .await?;
        self.hooks.before_commit(&mut tx, attempt).await?;
        db::authenticate(&mut tx, &self.credentials, self.hooks.now(), false, None).await?;
        tx.commit().await?;
        drop(conn);
        self.hooks.after_commit(pool).await?;
        Ok(response(status, envelope, false))
    }
}

pub async fn check_items(db: &mut PgConnection, acl: &Acl, scope: &Scope) -> Result<()> {
    for item in &scope.item_ids {
        catalog::visible_item(db, acl, *item).await?;
    }
    Ok(())
}

#[expect(
    clippy::too_many_arguments,
    reason = "the dispatcher receives the guarded command environment"
)]
async fn dispatch(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    command: &str,
    input: &Value,
    submitted: &Value,
    target: &Value,
    resources: &Discovery,
) -> Result<Value> {
    let places = &resources.business;
    match command {
        "POST /items" => catalog::write_item(db, acl, input.uuid("id"), input, false).await,
        "PUT /items/{id}" => catalog::write_item(db, acl, target.uuid("id"), input, true).await,
        "POST /lots" => catalog::write_lot(db, acl, input.uuid("id"), input, false).await,
        "PUT /lots/{id}" => catalog::write_lot(db, acl, target.uuid("id"), input, true).await,
        "POST /units/tracked" => catalog::write_unit(db, acl, input).await,
        "PUT /admin/grants" => catalog::replace_grants(db, acl, input).await,
        "POST /places/{id}/retire" => {
            catalog::retire(
                db,
                acl,
                target.uuid("id"),
                input.integer("expectedRevision"),
                actor,
                now,
            )
            .await
        }
        "POST /counts" => workflows::preview(db, acl, actor, now, input, submitted, places).await,
        "POST /counts/{id}/confirm" => {
            workflows::confirm(db, acl, actor, now, target.uuid("id"), input, places).await
        }
        "POST /openings/replace" => workflows::opening(db, acl, actor, now, input, submitted).await,
        "POST /rooms/{id}/go-live" => {
            workflows::go_live(
                db,
                acl,
                actor,
                now,
                target.uuid("id"),
                input.integer("expectedRevision"),
                places,
            )
            .await
        }
        "POST /events/{E}/corrections" => {
            let original = target.event("E");
            let mode = input.text("mode");
            let kind = match mode {
                "adjust" => "correction",
                "reverse" => "reverse",
                _ => "provenance",
            };
            let mut plan = Plan::new(kind, actor, now, now, places);
            plan.original = Some(original);
            corrections::correction_plan(db, acl, plan, input, submitted, None)
                .await?
                .post(db, acl)
                .await
        }
        "POST /custody-recoveries" => {
            corrections::recovery(
                db,
                acl,
                Plan::new("custody_recovery", actor, now, now, places),
                input,
            )
            .await
        }
        _ => {
            ordinary_plan(
                db,
                acl,
                Plan::new(command_kind(command, input).0, actor, now, now, places),
                input,
                submitted,
                command,
                None,
            )
            .await?
            .post(db, acl)
            .await
        }
    }
}

pub fn command_kind(command: &str, input: &Value) -> (&'static str, &'static str) {
    match command {
        "POST /receipts" => ("receipt", "receipt"),
        "POST /issues" => (
            "issue",
            match input.text("purpose") {
                "dispose" => "dispose",
                "loss" => "adjust",
                _ => "issue",
            },
        ),
        "POST /transfers" => ("transfer", "transfer"),
        "POST /loans" => ("checkout", "lend"),
        "POST /settlements" => ("settle", "settle"),
        "POST /damage" => ("damage", "damage"),
        "POST /repairs" => ("repair", "repair"),
        _ => unreachable!(),
    }
}

pub async fn ordinary_plan(
    db: &mut PgConnection,
    acl: &Acl,
    mut plan: Plan,
    input: &Value,
    submitted: &Value,
    command: &str,
    pinned: Option<(Instant, bool)>,
) -> Result<Plan> {
    let (_, cap) = command_kind(command, input);
    acl.require(cap, &plan.places)?;
    if !input.array("evidence").is_empty() {
        acl.require("attach", &plan.places)?;
    }
    acl.eligible(&plan.places, "live")?;
    let (at, explicit) = match pinned {
        Some(value) => value,
        None => db::effective(
            plan.recorded,
            input.opt_text("effectiveAt").and_then(wire::instant),
        )?,
    };
    if at > plan.recorded {
        return Err(Error::code("INVALID_TIME"));
    }
    if explicit {
        acl.require("backdate", &plan.places)?;
    }
    db::check_boundary(db, &plan.places, at, None).await?;
    plan.effective = at;
    ledger::ordinary_plan(db, plan, input, submitted, command).await
}
