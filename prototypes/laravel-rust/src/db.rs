use std::{
    collections::{BTreeMap, BTreeSet},
    sync::atomic::{AtomicBool, Ordering},
};

use axum::http::{HeaderMap, header::COOKIE};
use base64::{Engine as _, engine::general_purpose::URL_SAFE_NO_PAD};
use chrono::{Duration, Utc};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection, PgPool, Row, postgres::PgPoolOptions};
use subtle::ConstantTimeEq;
use uuid::Uuid;

use crate::{
    error::{Error, Result},
    wire::{self, Instant},
};

pub async fn pool(url: &str) -> Result<PgPool> {
    connect(url, "SET ROLE kufang_app;", 12).await
}

pub async fn connect(url: &str, role: &'static str, maximum: u32) -> Result<PgPool> {
    Ok(PgPoolOptions::new()
        .max_connections(maximum)
        .after_connect(move |connection, _| {
            Box::pin(async move {
                sqlx::raw_sql(role).execute(&mut *connection).await?;
                sqlx::raw_sql("SET search_path = kufang, public; SET timezone = 'UTC';")
                    .execute(connection)
                    .await?;
                Ok(())
            })
        })
        .connect(url)
        .await?)
}

pub async fn event_scope_places(db: &mut PgConnection, events: &[i64]) -> Result<BTreeSet<Uuid>> {
    // An opening without covered holdings still belongs to its room. A
    // scope-less provenance link inherits the scope of the event it documents.
    Ok(sqlx::query_scalar(
        "WITH RECURSIVE scoped_events AS (
            SELECT id,original_id FROM event WHERE id=ANY($1)
            UNION
            SELECT original.id,original.original_id FROM scoped_events e
            JOIN event original ON original.id=e.original_id
            WHERE NOT EXISTS(SELECT 1 FROM event_place WHERE event_id=e.id)
        )
        SELECT p.place_id FROM event_place p JOIN scoped_events e ON e.id=p.event_id
        UNION
        SELECT r.room_id FROM opening_revision r JOIN scoped_events e ON e.id=r.event_id
        WHERE NOT EXISTS(SELECT 1 FROM event_place WHERE event_id=e.id)",
    )
    .bind(events)
    .fetch_all(db)
    .await?
    .into_iter()
    .collect())
}

#[derive(Clone, Default)]
pub struct Hooks {
    pub enabled: bool,
    clock: Option<Instant>,
    gates: [Option<i32>; 6],
    fault: Option<Fault>,
}

#[derive(Clone, Copy)]
enum Fault {
    Rollback,
    SerializationOnce,
    DeadlockOnce,
    SerializationAlways,
}

impl Hooks {
    pub fn parse(headers: &HeaderMap, enabled: bool) -> Result<Self> {
        if !enabled {
            return Ok(Self::default());
        }
        let clock = headers
            .get("X-P3A-Clock")
            .map(|v| {
                let text = v.to_str().map_err(|_| Error::invalid("/X-P3A-Clock"))?;
                wire::instant(text)
                    .filter(|time| wire::timestamp(*time) == text)
                    .ok_or_else(|| Error::invalid("/X-P3A-Clock"))
            })
            .transpose()?;
        let mut gates = [None; 6];
        for (index, name) in [
            "X-P3A-Gate-After-Claim",
            "X-P3A-Gate-After-Guards",
            "X-P3A-Gate-Before-Commit",
            "X-P3A-Gate-After-Commit",
            "X-P3A-Gate-Read-Snapshot",
            "X-P3A-Gate-Before-Account-Lock",
        ]
        .into_iter()
        .enumerate()
        {
            if let Some(value) = headers.get(name) {
                gates[index] = Some(
                    value
                        .to_str()
                        .ok()
                        .and_then(|text| {
                            text.parse::<i32>()
                                .ok()
                                .filter(|id| *id > 0 && id.to_string() == text)
                        })
                        .ok_or_else(|| Error::invalid(format!("/{name}")))?,
                );
            }
        }
        let fault = match headers.get("X-P3A-Fault").map(|value| value.as_bytes()) {
            None => None,
            Some(b"rollback-before-commit") => Some(Fault::Rollback),
            Some(b"serialization-once-before-commit") => Some(Fault::SerializationOnce),
            Some(b"deadlock-once-before-commit") => Some(Fault::DeadlockOnce),
            Some(b"serialization-always-before-commit") => Some(Fault::SerializationAlways),
            _ => return Err(Error::invalid("/X-P3A-Fault")),
        };
        Ok(Self {
            enabled,
            clock,
            gates,
            fault,
        })
    }

    pub fn now(&self) -> Instant {
        if self.enabled {
            return self
                .clock
                .unwrap_or_else(|| wire::instant("2026-10-15T16:00:00Z").unwrap());
        }
        Instant::from_timestamp_micros(Utc::now().timestamp_micros()).unwrap()
    }

    pub async fn gate(&self, db: &mut PgConnection, index: usize) -> Result<()> {
        if let Some(key) = self.gates[index] {
            test_gate(db, key).await?;
        }
        Ok(())
    }

    pub async fn after_commit(&self, pool: &PgPool) -> Result<()> {
        if let Some(key) = self.gates[3] {
            pause(pool, key).await?;
        }
        Ok(())
    }

    pub async fn read_snapshot(&self, db: &mut PgConnection) -> Result<()> {
        if self.gates[4].is_some() {
            sqlx::query("SET LOCAL lock_timeout='15s'")
                .execute(&mut *db)
                .await?;
        }
        self.gate(db, 4).await
    }

    pub async fn before_commit(&self, db: &mut PgConnection, attempt: usize) -> Result<()> {
        self.gate(db, 2).await?;
        let sql = match (self.fault, attempt) {
            (Some(Fault::Rollback), _) => return Err(Error::code("RETRYABLE")),
            (Some(Fault::SerializationOnce), 0) | (Some(Fault::SerializationAlways), _) => {
                "DO $$ BEGIN RAISE SQLSTATE '40001' USING MESSAGE = 'P3a injected serialization failure'; END; $$"
            }
            (Some(Fault::DeadlockOnce), 0) => {
                "DO $$ BEGIN RAISE SQLSTATE '40P01' USING MESSAGE = 'P3a injected deadlock'; END; $$"
            }
            _ => return Ok(()),
        };
        sqlx::query(sql).execute(db).await?;
        Ok(())
    }
}

pub async fn test_gate(db: &mut PgConnection, key: i32) -> Result<()> {
    sqlx::query("SELECT pg_advisory_xact_lock(1345536257, $1)")
        .bind(key)
        .execute(db)
        .await?;
    Ok(())
}

pub async fn pause(pool: &PgPool, key: i32) -> Result<()> {
    let mut tx = pool.begin().await?;
    test_gate(&mut tx, key).await?;
    tx.commit().await?;
    Ok(())
}

pub fn env_gate(enabled: bool, name: &str) -> Result<Option<i32>> {
    if !enabled {
        return Ok(None);
    }
    std::env::var(name)
        .ok()
        .filter(|value| !value.is_empty())
        .map(|value| {
            value
                .parse()
                .ok()
                .filter(|key| *key > 0)
                .ok_or_else(|| Error::invalid(name))
        })
        .transpose()
}

pub fn token_digest(text: &str) -> Option<String> {
    let raw = URL_SAFE_NO_PAD.decode(text).ok()?;
    (raw.len() == 32 && URL_SAFE_NO_PAD.encode(&raw) == text).then(|| wire::digest(&raw))
}

pub struct Credentials {
    pub session: String,
    csrf: Option<String>,
}

impl Credentials {
    pub fn for_job(session: String) -> Self {
        Self {
            session,
            csrf: None,
        }
    }

    pub fn extract(headers: &HeaderMap) -> Result<Self> {
        let mut cookies = headers
            .get_all(COOKIE)
            .iter()
            .filter_map(|v| v.to_str().ok())
            .flat_map(|text| text.split(';'))
            .filter_map(|cookie| cookie.trim().strip_prefix("kufang_session="));
        let session = cookies
            .next()
            .and_then(token_digest)
            .ok_or_else(|| Error::code("UNAUTHENTICATED"))?;
        if cookies.next().is_some() {
            return Err(Error::code("UNAUTHENTICATED"));
        }
        let mut tokens = headers.get_all("X-CSRF-Token").iter();
        let csrf = tokens
            .next()
            .and_then(|v| v.to_str().ok())
            .and_then(token_digest)
            .filter(|_| tokens.next().is_none());
        Ok(Self { session, csrf })
    }
}

pub struct Principal {
    pub id: Uuid,
    pub expires: Instant,
}

pub async fn authenticate(
    db: &mut PgConnection,
    credentials: &Credentials,
    now: Instant,
    write: bool,
    update_account: Option<Uuid>,
) -> Result<Principal> {
    let actor = session_account(db, &credentials.session)
        .await?
        .ok_or_else(|| Error::code("UNAUTHENTICATED"))?;
    if write {
        lock_accounts(
            db,
            std::iter::once((actor, false)).chain(update_account.map(|id| (id, true))),
        )
        .await?;
        lock_session(db, &credentials.session, false).await?;
    }
    verify_session(db, credentials, now, actor, write).await
}

pub async fn session_account(db: &mut PgConnection, digest: &str) -> Result<Option<Uuid>> {
    Ok(
        sqlx::query_scalar("SELECT account_id FROM auth_session WHERE token_digest = $1")
            .bind(digest)
            .fetch_optional(db)
            .await?,
    )
}

pub async fn lock_accounts(
    db: &mut PgConnection,
    accounts: impl IntoIterator<Item = (Uuid, bool)>,
) -> Result<()> {
    let mut ordered = BTreeMap::new();
    for (id, exclusive) in accounts {
        *ordered.entry(id).or_insert(false) |= exclusive;
    }
    for (id, exclusive) in ordered {
        let sql = if exclusive {
            "SELECT id FROM account WHERE id = $1 FOR UPDATE"
        } else {
            "SELECT id FROM account WHERE id = $1 FOR SHARE"
        };
        sqlx::query(sql).bind(id).execute(&mut *db).await?;
    }
    Ok(())
}

pub async fn lock_session(db: &mut PgConnection, digest: &str, exclusive: bool) -> Result<()> {
    let sql = if exclusive {
        "SELECT token_digest FROM auth_session WHERE token_digest=$1 FOR UPDATE"
    } else {
        "SELECT token_digest FROM auth_session WHERE token_digest=$1 FOR SHARE"
    };
    sqlx::query(sql).bind(digest).execute(db).await?;
    Ok(())
}

pub async fn verify_session(
    db: &mut PgConnection,
    credentials: &Credentials,
    now: Instant,
    actor: Uuid,
    csrf: bool,
) -> Result<Principal> {
    let row = sqlx::query("SELECT s.expires_at, s.csrf_digest::text FROM auth_session s JOIN account a ON a.id=s.account_id
        WHERE s.token_digest=$1 AND s.account_id=$2 AND a.enabled AND s.expires_at>$3")
        .bind(&credentials.session).bind(actor).bind(now).fetch_optional(&mut *db).await?
        .ok_or_else(|| Error::code("UNAUTHENTICATED"))?;
    if csrf {
        let expected: String = row.try_get("csrf_digest")?;
        if !credentials
            .csrf
            .as_ref()
            .is_some_and(|actual| bool::from(actual.as_bytes().ct_eq(expected.as_bytes())))
        {
            return Err(Error::code("CSRF"));
        }
    }
    Ok(Principal {
        id: actor,
        expires: row.try_get("expires_at")?,
    })
}

pub async fn advisory(
    db: &mut PgConnection,
    class: &str,
    key: &str,
    exclusive: bool,
) -> Result<()> {
    let sql = if exclusive {
        "SELECT pg_advisory_xact_lock(hashtextextended($1, 0))"
    } else {
        "SELECT pg_advisory_xact_lock_shared(hashtextextended($1, 0))"
    };
    sqlx::query(sql)
        .bind(format!("kufang:{class}:{key}"))
        .execute(db)
        .await?;
    Ok(())
}

#[derive(Debug, Clone, FromRow)]
pub struct Place {
    pub id: Uuid,
    pub parent_id: Option<Uuid>,
    pub room_id: Option<Uuid>,
    pub code: String,
    pub label: String,
    pub kind: String,
    pub storable: bool,
    pub retired: bool,
    pub phase: Option<String>,
    pub revision: i64,
    pub live_at: Option<Instant>,
}

impl Place {
    pub fn wire(&self) -> Value {
        json!({"id":self.id,"parentId":self.parent_id,"roomId":self.room_id,"code":self.code,
            "label":self.label,"kind":self.kind,"storable":self.storable,"retired":self.retired,
            "phase":self.phase,"revision":self.revision,"liveAt":self.live_at.map(wire::timestamp)})
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Mode {
    Deny,
    Direct,
    Approval,
}

pub struct Acl {
    pub places: BTreeMap<Uuid, Place>,
    grants: BTreeMap<(String, Option<Uuid>), Mode>,
    validate_approval: bool,
    deferred_denial: Option<AtomicBool>,
}

impl Acl {
    pub async fn load(db: &mut PgConnection, actor: Uuid) -> Result<Self> {
        let places = sqlx::query_as::<_, Place>("SELECT * FROM place")
            .fetch_all(&mut *db)
            .await?
            .into_iter()
            .map(|place| (place.id, place))
            .collect();
        let grants = sqlx::query_as::<_, (String, Option<Uuid>, String)>(
            "SELECT name,place_id,mode FROM capability WHERE account_id=$1",
        )
        .bind(actor)
        .fetch_all(&mut *db)
        .await?
        .into_iter()
        .map(|(name, place, mode)| {
            let mode = match mode.as_str() {
                "direct" => Mode::Direct,
                "approval" => Mode::Approval,
                _ => Mode::Deny,
            };
            ((name, place), mode)
        })
        .collect();
        Ok(Self {
            places,
            grants,
            validate_approval: false,
            deferred_denial: None,
        })
    }

    pub fn ancestry(&self, key: Uuid) -> Vec<Uuid> {
        let mut ids = Vec::new();
        let mut current = Some(key);
        while let Some(id) = current {
            if ids.contains(&id) {
                break;
            }
            let Some(place) = self.places.get(&id) else {
                break;
            };
            ids.push(id);
            current = place.parent_id;
        }
        ids
    }

    pub fn mode(&self, capability: &str, id: Option<Uuid>) -> Mode {
        let ancestry = id
            .into_iter()
            .flat_map(|id| self.ancestry(id))
            .map(Some)
            .chain(std::iter::once(None));
        ancestry
            .filter_map(|ancestor| self.grants.get(&(capability.to_owned(), ancestor)).copied())
            .next()
            .unwrap_or(Mode::Deny)
    }

    pub fn can_read(&self, id: Uuid) -> bool {
        self.places.contains_key(&id) && self.mode("read", Some(id)) == Mode::Direct
    }

    pub fn read_place(&self, id: Uuid) -> Result<&Place> {
        self.places
            .get(&id)
            .filter(|_| self.can_read(id))
            .ok_or_else(|| Error::code("NOT_FOUND"))
    }

    pub fn visible_place(&self, id: Uuid) -> Result<&Place> {
        self.places
            .get(&id)
            .filter(|p| {
                self.can_read(id) || (!p.storable && !self.visible_leaves(Some(id)).is_empty())
            })
            .ok_or_else(|| Error::code("NOT_FOUND"))
    }

    pub fn leaves(&self, root: Option<Uuid>) -> BTreeSet<Uuid> {
        self.places
            .values()
            .filter(|p| p.storable && root.is_none_or(|root| self.ancestry(p.id).contains(&root)))
            .map(|p| p.id)
            .collect()
    }

    pub fn visible_leaves(&self, root: Option<Uuid>) -> BTreeSet<Uuid> {
        self.leaves(root)
            .into_iter()
            .filter(|id| self.can_read(*id))
            .collect()
    }

    pub fn allow_approval_mode(mut self) -> Self {
        self.validate_approval = true;
        self
    }

    pub fn for_approval_basis(mut self) -> Self {
        self.validate_approval = true;
        self.deferred_denial = Some(AtomicBool::new(false));
        self
    }

    pub fn approval_capabilities_checked(&self) -> Result<()> {
        if self
            .deferred_denial
            .as_ref()
            .is_some_and(|denied| denied.load(Ordering::Relaxed))
        {
            return Err(Error::code("FORBIDDEN"));
        }
        Ok(())
    }

    pub fn require(&self, capability: &str, places: &BTreeSet<Uuid>) -> Result<()> {
        let result = self.require_mode(capability, places);
        if let Some(denied) = &self.deferred_denial
            && result.is_err()
        {
            denied.store(true, Ordering::Relaxed);
            return Ok(());
        }
        result
    }

    fn require_mode(&self, capability: &str, places: &BTreeSet<Uuid>) -> Result<()> {
        let mut needs_approval = false;
        for place in places
            .iter()
            .copied()
            .map(Some)
            .chain(places.is_empty().then_some(None))
        {
            match self.mode(capability, place) {
                Mode::Deny => return Err(Error::code("FORBIDDEN")),
                Mode::Approval if matches!(capability, "adjust" | "dispose") => {
                    needs_approval = !self.validate_approval
                }
                Mode::Approval => return Err(Error::code("FORBIDDEN")),
                Mode::Direct => (),
            }
        }
        if needs_approval {
            Err(Error::code("APPROVAL_REQUIRED"))
        } else {
            Ok(())
        }
    }

    pub fn eligible(&self, places: &BTreeSet<Uuid>, phase: &str) -> Result<()> {
        self.eligible_places(places, phase, false)
    }

    pub fn provenance_eligible(&self, places: &BTreeSet<Uuid>) -> Result<()> {
        self.eligible_places(places, "live", true)
    }

    fn eligible_places(
        &self,
        places: &BTreeSet<Uuid>,
        phase: &str,
        allow_room: bool,
    ) -> Result<()> {
        for id in places {
            let place = &self.places[id];
            let eligible = place.storable || (allow_room && place.kind == "room");
            if !eligible
                || self
                    .ancestry(*id)
                    .iter()
                    .any(|ancestor| self.places[ancestor].retired)
            {
                return Err(Error::code("PLACE_INELIGIBLE"));
            }
        }
        for id in places {
            let room = self.places[id].room_id.and_then(|id| self.places.get(&id));
            if room.and_then(|room| room.phase.as_deref()) != Some(phase) {
                return Err(Error::code("ROOM_PHASE"));
            }
        }
        Ok(())
    }

    pub async fn guard_places(&self, db: &mut PgConnection, update: &BTreeSet<Uuid>) -> Result<()> {
        let ancestors: BTreeSet<_> = update.iter().flat_map(|id| self.ancestry(*id)).collect();
        let rooms: BTreeSet<_> = update
            .iter()
            .filter_map(|id| self.places.get(id)?.room_id)
            .collect();
        let mut keys: Vec<_> = ancestors.union(&rooms).copied().collect();
        keys.sort_by_key(|id| (self.ancestry(*id).len(), *id));
        for id in keys {
            let sql = if update.contains(&id) || rooms.contains(&id) {
                "SELECT id FROM place WHERE id=$1 FOR UPDATE"
            } else {
                "SELECT id FROM place WHERE id=$1 FOR SHARE"
            };
            sqlx::query(sql).bind(id).execute(&mut *db).await?;
        }
        Ok(())
    }
}

#[derive(Default, Clone, Debug, Eq, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Scope {
    pub place_ids: BTreeSet<Uuid>,
    pub item_ids: BTreeSet<Uuid>,
    pub upload_ids: BTreeSet<Uuid>,
    pub attachment_ids: BTreeSet<Uuid>,
    pub resources: BTreeSet<Resource>,
}

#[derive(Clone, Debug, Eq, PartialEq, Ord, PartialOrd, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Resource {
    #[serde(rename = "type")]
    pub kind: String,
    pub id: Uuid,
    pub owner_id: Uuid,
}

impl Scope {
    pub async fn check(&self, db: &mut PgConnection, acl: &Acl, actor: Uuid) -> Result<()> {
        if self.place_ids.iter().any(|id| !acl.can_read(*id)) {
            return Err(Error::code("NOT_FOUND"));
        }
        if self
            .resources
            .iter()
            .any(|resource| resource.owner_id != actor)
        {
            return Err(Error::code("NOT_FOUND"));
        }
        for resource in &self.resources {
            if resource.kind == "report" {
                crate::reports::check_receipt(db, acl, actor, resource.id).await?;
            }
        }
        for id in &self.attachment_ids {
            crate::media::check_attachment(db, acl, actor, *id).await?;
        }
        for id in &self.upload_ids {
            let owned: bool = sqlx::query_scalar(
                "SELECT EXISTS(SELECT 1 FROM staged_upload WHERE id=$1 AND actor_id=$2)",
            )
            .bind(id)
            .bind(actor)
            .fetch_one(&mut *db)
            .await?;
            if !owned {
                return Err(Error::code("NOT_FOUND"));
            }
        }
        Ok(())
    }
}

pub fn effective(now: Instant, supplied: Option<Instant>) -> Result<(Instant, bool)> {
    match supplied {
        Some(value) if value > now + Duration::minutes(5) => Err(Error::code("INVALID_TIME")),
        Some(value) if value < now => Ok((value, true)),
        _ => Ok((now, false)),
    }
}

pub async fn check_boundary(
    db: &mut PgConnection,
    places: &BTreeSet<Uuid>,
    time: Instant,
    original: Option<(Instant, i64)>,
) -> Result<()> {
    let places: Vec<_> = places.iter().copied().collect();
    let last: Option<(Instant, i64)> = sqlx::query_as(
        "SELECT e.effective_at,e.id FROM count_scope cs
        JOIN count_session c ON c.id=cs.count_id JOIN event e ON e.id=c.event_id
        WHERE cs.place_id=ANY($1) ORDER BY e.effective_at DESC,e.id DESC LIMIT 1",
    )
    .bind(places)
    .fetch_optional(db)
    .await?;
    if last.is_some_and(|boundary| {
        time < boundary.0 || original.is_some_and(|original| original <= boundary)
    }) {
        return Err(Error::code("COUNT_BOUNDARY"));
    }
    Ok(())
}

pub async fn bump_places(db: &mut PgConnection, acl: &Acl, ids: &BTreeSet<Uuid>) -> Result<()> {
    bump_places_except(db, acl, ids, None).await
}

pub async fn bump_places_except(
    db: &mut PgConnection,
    acl: &Acl,
    ids: &BTreeSet<Uuid>,
    transitioned: Option<Uuid>,
) -> Result<()> {
    let keys: BTreeSet<_> = ids
        .iter()
        .copied()
        .chain(ids.iter().filter_map(|id| acl.places[id].room_id))
        .collect();
    if keys
        .iter()
        .any(|id| acl.places[id].revision >= i64::from(i32::MAX))
    {
        return Err(Error::code("STALE_VERSION"));
    }
    let bumped: Vec<_> = keys
        .into_iter()
        .filter(|id| Some(*id) != transitioned)
        .collect();
    sqlx::query("UPDATE place SET revision=revision+1 WHERE id=ANY($1)")
        .bind(bumped)
        .execute(db)
        .await?;
    Ok(())
}
