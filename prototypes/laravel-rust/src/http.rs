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
    catalog, corrections,
    db::{self, Acl, Credentials, Hooks, Scope},
    discovery::Discovery,
    error::{Error, Result},
    ledger::{self, Plan},
    reads,
    wire::{self, Input, Instant},
    workflows,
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
            if method == "POST" {
                router.post(path, handler);
            } else {
                router.put(path, handler);
            }
        }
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

fn respond(result: Result<Response>) -> Response {
    let mut response = result.unwrap_or_else(IntoResponse::into_response);
    response.headers_mut().insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("private, no-store"),
    );
    response
}

fn response(status: u16, body: Value, replayed: bool) -> Response {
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
    let credentials = Credentials::extract(request.headers())?;
    let hooks = Hooks::parse(request.headers(), state.hooks)?;
    let now = hooks.now();
    let mut tx = state.pool.begin().await?;
    sqlx::query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY")
        .execute(&mut *tx)
        .await?;
    let actor = db::authenticate(&mut tx, &credentials, now, false, None).await?;
    let target = target(route, request.uri().path())?;
    let params = reads::parameters(route, request.uri().query())?;
    let acl = Acl::load(&mut tx, actor.id).await?;
    hooks.read_snapshot(&mut tx).await?;
    let value = match route {
        "/session" => json!({"accountId":actor.id,"expiresAt":wire::timestamp(actor.expires)}),
        "/items/{id}" => {
            catalog::visible_item(&mut tx, &acl, target.uuid("id"))
                .await?
                .response(&mut tx)
                .await?
        }
        "/places/{id}" => acl.visible_place(target.uuid("id"))?.wire(),
        "/scan" => {
            let code = params
                .get("code")
                .filter(|s| !s.is_empty() && !s.contains('\0'))
                .ok_or_else(|| Error::invalid("/code"))?;
            if params.len() != 1 {
                return Err(Error::invalid(""));
            }
            catalog::scan(&mut tx, &acl, code).await?
        }
        "/events/{E}" => reads::event(&mut tx, &acl, target.event("E")).await?,
        "/loans/{E}" => reads::loan(&mut tx, &acl, target.event("E"), now).await?,
        "/holdings" | "/fefo" => {
            reads::browse(
                &mut tx,
                &acl,
                actor.id,
                now,
                &params,
                &state.cursor_key,
                route == "/fefo",
            )
            .await?
        }
        "/balances" => reads::balances(&mut tx, &acl, now, &params).await?,
        "/losses" => reads::losses(&mut tx, &acl, now, &params).await?,
        _ => unreachable!(),
    };
    tx.commit().await?;
    Ok(response(200, json!({"data":value}), false))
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
    let good_media = parts
        .headers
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
    if parts
        .headers
        .get(header::CONTENT_LENGTH)
        .and_then(|length| length.to_str().ok()?.parse::<u64>().ok())
        .is_some_and(|length| length > BODY_LIMIT as u64)
    {
        return Err(Error::code("LIMIT"));
    }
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

async fn read_body(body: Body) -> Result<axum::body::Bytes> {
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
struct Receipt {
    digest: String,
    targets: sqlx::types::Json<Scope>,
    response: Value,
    http_status: i16,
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
        let actor = db::authenticate(
            &mut tx,
            &self.credentials,
            self.hooks.now(),
            true,
            account_update,
        )
        .await?
        .id;
        let input = wire::normalize(self.command, self.parsed.clone())?;
        let target = target(self.command.split_once(' ').unwrap().1, &self.path)?;
        let key = self
            .headers
            .get("Idempotency-Key")
            .and_then(|header| header.to_str().ok())
            .and_then(wire::id)
            .ok_or_else(|| Error::invalid("/Idempotency-Key"))?;
        let digest = wire::request_digest(self.command, &target, &input);
        db::advisory(
            &mut tx,
            "request-receipt",
            &format!("{actor}:{}:{key}", self.command),
            true,
        )
        .await?;
        self.hooks.gate(&mut tx, 0).await?;
        let mut acl = Acl::load(&mut tx, actor).await?;
        let receipt: Option<Receipt> = sqlx::query_as(
            "SELECT digest::text,targets,response,http_status
            FROM request_receipt WHERE actor_id=$1 AND command=$2 AND request_key=$3",
        )
        .bind(actor)
        .bind(self.command)
        .bind(key)
        .fetch_optional(&mut *tx)
        .await?;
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
            if receipt.digest != digest {
                return Err(Error::code("KEY_CONFLICT"));
            }
            tx.commit().await?;
            return Ok(response(receipt.http_status as u16, receipt.response, true));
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
        let envelope = json!({"data":value});
        db::authenticate(&mut tx, &self.credentials, self.hooks.now(), false, None).await?;
        sqlx::query("INSERT INTO request_receipt (actor_id,command,request_key,digest,targets,response,http_status)
            VALUES ($1,$2,$3,$4,$5,$6,$7)").bind(actor).bind(self.command).bind(key).bind(digest)
            .bind(sqlx::types::Json(resources.scope)).bind(&envelope).bind(status as i16).execute(&mut *tx).await?;
        self.hooks.before_commit(&mut tx, attempt).await?;
        db::authenticate(&mut tx, &self.credentials, self.hooks.now(), false, None).await?;
        tx.commit().await?;
        if self.hooks.after_commit() {
            let mut gate = conn.begin().await?;
            sqlx::query("SET LOCAL lock_timeout='15s'")
                .execute(&mut *gate)
                .await?;
            self.hooks.gate(&mut gate, 3).await?;
            gate.commit().await?;
        }
        Ok(response(status, envelope, false))
    }
}

async fn check_items(db: &mut PgConnection, acl: &Acl, scope: &Scope) -> Result<()> {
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
            corrections::correction(db, acl, plan, input, submitted).await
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
            let (kind, cap) = match command {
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
            };
            acl.require(cap, places)?;
            acl.eligible(places, "live")?;
            let (at, explicit) =
                db::effective(now, input.opt_text("effectiveAt").and_then(wire::instant))?;
            if explicit {
                acl.require("backdate", places)?;
            }
            db::check_boundary(db, places, at, None).await?;
            ledger::ordinary(
                db,
                acl,
                Plan::new(kind, actor, now, at, places),
                input,
                submitted,
                command,
            )
            .await
        }
    }
}
