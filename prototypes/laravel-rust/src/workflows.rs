use std::collections::{BTreeMap, BTreeSet};

use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection};
use uuid::Uuid;

use crate::{
    catalog::Item,
    db::{self, Acl},
    error::{Error, Result},
    ledger::{self, Key, Plan, Use},
    wire::{self, Input, Instant, Qty},
};

#[derive(FromRow)]
struct Balance {
    #[sqlx(flatten)]
    key: Key,
    qty: Qty,
}

async fn balances(
    db: &mut PgConnection,
    places: &BTreeSet<Uuid>,
    at: Option<Instant>,
) -> Result<BTreeMap<Key, Qty>> {
    let sql = if at.is_some() {
        "SELECT h.place_id,h.item_id,h.condition,h.lot_id,h.tracked_unit_id,sum(d.qty) AS qty FROM holding h
            JOIN stock_delta d ON d.holding_id=h.id WHERE h.place_id=ANY($1) AND d.effective_at <= $2
            GROUP BY h.id HAVING bool_or(d.qty>0)"
    } else {
        "SELECT h.place_id,h.item_id,h.condition,h.lot_id,h.tracked_unit_id,h.qty::numeric FROM holding h WHERE h.place_id=ANY($1) AND h.qty>0"
    };
    let query = sqlx::query_as::<_, Balance>(sql).bind(Vec::from_iter(places.iter().copied()));
    let rows = if let Some(at) = at {
        query.bind(at).fetch_all(db).await?
    } else {
        query.fetch_all(db).await?
    };
    Ok(rows.into_iter().map(|row| (row.key, row.qty)).collect())
}

#[derive(FromRow)]
struct CountRow {
    #[sqlx(flatten)]
    key: Key,
    baseline: Qty,
    observed: Option<Qty>,
    reason: Option<String>,
    damage_from: Value,
}

impl CountRow {
    fn response(&self) -> Value {
        json!({"key":self.key,"baseline":wire::decimal(&self.baseline),
            "observed":self.observed.as_ref().map(wire::decimal),"reason":self.reason,"damageFrom":self.damage_from})
    }

    fn delta(&self) -> Option<Qty> {
        self.observed
            .as_ref()
            .map(|qty| qty - &self.baseline)
            .filter(|qty| *qty != 0)
    }
}

async fn count_custody(db: &mut PgConnection, unit: Uuid, key: &Key) -> Result<bool> {
    Ok(sqlx::query_scalar(
        "SELECT EXISTS(SELECT 1 FROM holding WHERE tracked_unit_id=$1 AND place_id=$2
            AND item_id=$3 AND lot_id IS NOT DISTINCT FROM $4 AND condition=$5 AND qty>0)
            OR NOT EXISTS(SELECT 1 FROM allocation WHERE tracked_unit_id=$1)",
    )
    .bind(unit)
    .bind(key.place_id)
    .bind(key.item_id)
    .bind(key.lot_id)
    .bind(&key.condition)
    .fetch_one(db)
    .await?)
}

pub async fn preview(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    input: &Value,
    submitted: &Value,
    selected: &BTreeSet<Uuid>,
) -> Result<Value> {
    let id = input.uuid("id");
    if input.array("observations").is_empty() {
        return Err(Error::invalid("/observations"));
    }
    let requested: BTreeSet<_> = input
        .array("placeIds")
        .iter()
        .map(|v| wire::id(v.as_str().unwrap()).unwrap())
        .collect();
    if requested.is_empty() || &requested != selected {
        return Err(Error::invalid("/placeIds"));
    }
    acl.require("count", selected)?;
    acl.eligible(selected, "live")?;
    let (observed_at, explicit) =
        db::effective(now, input.opt_text("observedAt").and_then(wire::instant))?;
    if explicit {
        acl.require("backdate", selected)?;
    }
    let mut rows: BTreeMap<_, _> = balances(db, selected, Some(observed_at))
        .await?
        .into_iter()
        .map(|(key, qty)| {
            (
                key.clone(),
                CountRow {
                    key,
                    baseline: qty,
                    observed: None,
                    reason: None,
                    damage_from: json!([]),
                },
            )
        })
        .collect();
    let submitted_indices = Key::submitted_indices(submitted, "observations");
    for observation in input.array("observations") {
        let key = Key::from_input(&observation["key"]);
        let qty = observation.number("qty");
        let item = Item::load(db, key.item_id).await?;
        let pointer = format!("/observations/{}", submitted_indices[&key]);
        if qty < 0
            || !wire::quantity(&qty, i64::from(item.scale))
            || key.unit_id.is_some() && qty > 1
        {
            return Err(Error::at("UNREPRESENTABLE_QTY", format!("{pointer}/qty")));
        }
        let trace_qty = if key.unit_id.is_some() {
            Qty::from(1)
        } else {
            qty.clone()
        };
        ledger::trace_revision(db, &item, key.lot_id, key.unit_id, &trace_qty, &pointer).await?;
        if qty > 0
            && let Some(unit) = key.unit_id
            && !count_custody(db, unit, &key).await?
        {
            return Err(Error::at("DEPENDENCY", pointer));
        }
        let row = rows.entry(key.clone()).or_insert_with(|| CountRow {
            key,
            baseline: Qty::from(0),
            observed: None,
            reason: None,
            damage_from: json!([]),
        });
        row.observed = Some(qty);
        row.reason = observation.opt_text("reason").map(str::to_owned);
        row.damage_from = observation["damageFrom"].clone();
    }
    let wire_rows: Vec<_> = rows.values().map(CountRow::response).collect();
    let scope: Vec<_> = selected
        .iter()
        .map(|id| json!({"placeId":id,"revision":acl.places[id].revision}))
        .collect();
    let observed = wire::timestamp(observed_at);
    let digest = wire::digest(&wire::canonical(&json!({
        "id":id,"observedAt":observed,"explicitBackdate":explicit,"scope":scope,"rows":wire_rows
    })));
    sqlx::query("INSERT INTO count_session (id,actor_id,observed_at,reviewed_at,review_snapshot,explicit_backdate,review_digest)
        VALUES ($1,$2,$3,$4,pg_current_snapshot(),$5,$6)")
        .bind(id).bind(actor).bind(observed_at).bind(now).bind(explicit).bind(&digest).execute(&mut *db).await?;
    for place in selected {
        sqlx::query("INSERT INTO count_scope (count_id,place_id,place_revision) VALUES ($1,$2,$3)")
            .bind(id)
            .bind(place)
            .bind(acl.places[place].revision)
            .execute(&mut *db)
            .await?;
    }
    for (i, row) in rows.values().enumerate() {
        sqlx::query("INSERT INTO count_row (count_id,place_id,row_no,item_id,lot_id,tracked_unit_id,condition,baseline,observed,reason,damage_from)
            VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11)")
            .bind(id).bind(row.key.place_id).bind(i as i32+1).bind(row.key.item_id).bind(row.key.lot_id).bind(row.key.unit_id)
            .bind(&row.key.condition).bind(&row.baseline).bind(&row.observed).bind(&row.reason).bind(&row.damage_from)
            .execute(&mut *db).await?;
    }
    Ok(json!({"id":id,"reviewDigest":digest,"observedAt":observed,"rows":wire_rows}))
}

pub async fn count_superseded(db: &mut PgConnection, id: Uuid) -> Result<bool> {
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

pub async fn confirm_plan(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    id: Uuid,
    input: &Value,
    places: &BTreeSet<Uuid>,
) -> Result<Plan> {
    let (at,explicit,digest,event): (Instant,bool,String,Option<i64>) =
        sqlx::query_as("SELECT observed_at,explicit_backdate,review_digest::text,event_id FROM count_session WHERE id=$1 FOR UPDATE")
            .bind(id).fetch_optional(&mut *db).await?.ok_or_else(|| Error::code("NOT_FOUND"))?;
    if event.is_some() || count_superseded(db, id).await? {
        return Err(Error::code("STALE_VERSION"));
    }
    if digest != input["reviewDigest"] {
        return Err(Error::at("REVIEW_REQUIRED", "/reviewDigest"));
    }
    let scope: Vec<(Uuid, i64)> = sqlx::query_as(
        "SELECT place_id,place_revision FROM count_scope WHERE count_id=$1 ORDER BY place_id",
    )
    .bind(id)
    .fetch_all(&mut *db)
    .await?;
    if scope
        .iter()
        .any(|(place, revision)| acl.places[place].revision != *revision)
    {
        return Err(Error::code("REVIEW_REQUIRED"));
    }
    let rows: Vec<CountRow> = sqlx::query_as("SELECT place_id,item_id,condition,lot_id,tracked_unit_id,baseline::numeric,observed::numeric,
        reason,damage_from FROM count_row WHERE count_id=$1 ORDER BY row_no,place_id").bind(id).fetch_all(&mut *db).await?;
    acl.require("count", places)?;
    if rows.iter().any(|row| row.delta().is_some()) {
        acl.require("adjust", places)?;
    }
    acl.eligible(places, "live")?;
    if at > now {
        return Err(Error::code("INVALID_TIME"));
    }
    if explicit {
        acl.require("backdate", places)?;
    }
    db::check_boundary(db, places, at, None).await?;
    let mut plan = Plan::new("count", actor, now, at, places);
    for row in rows {
        let sources = json!({"damageFrom":row.damage_from});
        let damage = Use::requested(&sources, &sources, "");
        if row.observed.as_ref().is_some_and(|qty| qty > &Qty::from(0))
            && let Some(unit) = row.key.unit_id
            && !count_custody(db, unit, &row.key).await?
        {
            return Err(Error::code("DEPENDENCY"));
        }
        if let Some(delta) = row.delta() {
            plan.lines
                .push(ledger::base_line(db, row.key, delta, damage, "count", String::new()).await?);
        } else if !damage.is_empty() {
            return Err(Error::code("ALLOCATION_MISMATCH"));
        }
    }
    Ok(plan)
}

pub async fn confirm(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    id: Uuid,
    input: &Value,
    places: &BTreeSet<Uuid>,
) -> Result<Value> {
    let plan = confirm_plan(db, acl, actor, now, id, input, places).await?;
    complete_count(db, acl, id, &plan).await
}

pub async fn complete_count(
    db: &mut PgConnection,
    acl: &Acl,
    id: Uuid,
    plan: &Plan,
) -> Result<Value> {
    let posted = plan.post(db, acl).await?;
    sqlx::query("UPDATE count_session SET event_id=$2 WHERE id=$1")
        .bind(id)
        .bind(posted.event("eventId"))
        .execute(db)
        .await?;
    Ok(posted)
}

pub async fn require_count_owner(db: &mut PgConnection, id: Uuid, actor: Uuid) -> Result<()> {
    let owned: bool = sqlx::query_scalar(
        "SELECT EXISTS(SELECT 1 FROM count_session WHERE id=$1 AND actor_id=$2)",
    )
    .bind(id)
    .bind(actor)
    .fetch_one(db)
    .await?;
    if !owned {
        return Err(Error::code("NOT_FOUND"));
    }
    Ok(())
}

pub async fn read_count(db: &mut PgConnection, acl: &Acl, actor: Uuid, id: Uuid) -> Result<Value> {
    require_count_owner(db, id, actor).await?;
    let discovery = crate::discovery::Discovery::collect(
        db,
        acl,
        "POST /counts/{id}/confirm",
        &json!({}),
        &json!({"id":id}),
    )
    .await?;
    discovery.scope.check(db, acl, actor).await?;
    crate::http::check_items(db, acl, &discovery.scope).await?;
    let (observed, digest): (Instant, String) =
        sqlx::query_as("SELECT observed_at,review_digest::text FROM count_session WHERE id=$1")
            .bind(id)
            .fetch_one(&mut *db)
            .await?;
    let rows: Vec<CountRow> = sqlx::query_as("SELECT place_id,item_id,condition,lot_id,tracked_unit_id,baseline::numeric,observed::numeric,
        reason,damage_from FROM count_row WHERE count_id=$1 ORDER BY row_no,place_id").bind(id).fetch_all(db).await?;
    let rows: Vec<_> = rows.iter().map(CountRow::response).collect();
    Ok(json!({"id":id,"reviewDigest":digest,"observedAt":wire::timestamp(observed),"rows":rows}))
}

fn version(actual: i64, requested: i64) -> Result<()> {
    if actual != requested || actual >= i64::from(i32::MAX) {
        Err(Error::code("STALE_VERSION"))
    } else {
        Ok(())
    }
}

async fn opening_damage(
    db: &mut PgConnection,
    key: &Key,
    mut requested: Qty,
    at: Instant,
) -> Result<Vec<Use>> {
    let available: Vec<(i64,Qty)> = sqlx::query_as("SELECT d.id,d.qty-coalesce(sum(u.qty),0) AS remaining
        FROM stock_delta d JOIN holding h ON h.id=d.holding_id LEFT JOIN damage_use u ON u.arrival_id=d.id
        WHERE h.place_id=$1 AND h.item_id=$2 AND h.condition='damaged' AND h.lot_id IS NOT DISTINCT FROM $3
            AND h.tracked_unit_id IS NOT DISTINCT FROM $4 AND d.qty>0 AND d.effective_at <= $5
            AND NOT EXISTS(SELECT 1 FROM damage_use restore WHERE restore.effect_id=d.id AND restore.qty<0)
        GROUP BY d.id ORDER BY d.effective_at,d.event_id,d.id")
        .bind(key.place_id).bind(key.item_id).bind(key.lot_id).bind(key.unit_id).bind(at).fetch_all(db).await?;
    let mut portions = Vec::new();
    for (id, qty) in available {
        if qty <= 0 {
            continue;
        }
        let take = qty.min(requested.clone());
        requested -= &take;
        portions.push(Use {
            arrival: id,
            qty: take,
            reverses: None,
            pointer: String::new(),
        });
        if requested == 0 {
            break;
        }
    }
    if requested != 0 {
        return Err(Error::code("DEPENDENCY"));
    }
    Ok(portions)
}

pub async fn opening(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    input: &Value,
    submitted: &Value,
) -> Result<Value> {
    let room_id = input.uuid("roomId");
    let room = acl.visible_place(room_id)?;
    version(room.revision, input.integer("expectedRevision"))?;
    let covered: BTreeSet<_> = acl
        .leaves(Some(room_id))
        .into_iter()
        .filter(|id| !acl.ancestry(*id).iter().any(|id| acl.places[id].retired))
        .collect();
    if covered.is_empty() {
        acl.require("commission", &BTreeSet::from([room_id]))?;
    } else {
        acl.require("commission", &covered)?;
    }
    if room.kind != "room" || room.retired {
        return Err(Error::code("PLACE_INELIGIBLE"));
    }
    if room.phase.as_deref() != Some("commissioning") {
        return Err(Error::code("ROOM_PHASE"));
    }
    acl.eligible(&covered, "commissioning")?;
    let found: bool = sqlx::query_scalar(
        "SELECT EXISTS(SELECT 1 FROM event_place ep JOIN event e ON e.id=ep.event_id
        LEFT JOIN opening_revision r ON r.event_id=e.id WHERE ep.place_id=ANY($1)
        AND (r.room_id IS DISTINCT FROM $2 OR e.effective_at>$3))
        OR EXISTS(SELECT 1 FROM loan_allocation WHERE source_place_id=ANY($1))",
    )
    .bind(Vec::from_iter(covered.iter().copied()))
    .bind(room_id)
    .bind(now)
    .fetch_one(&mut *db)
    .await?;
    if found {
        return Err(Error::code("ROOM_PHASE"));
    }
    let before = balances(db, &covered, None).await?;
    let submitted_indices = Key::submitted_indices(submitted, "targets");
    let mut target = BTreeMap::new();
    let mut target_serials = BTreeSet::new();
    for row in input.array("targets") {
        let key = Key::from_input(&row["key"]);
        let qty = row.number("qty");
        let pointer = format!("/targets/{}", submitted_indices[&key]);
        if !covered.contains(&key.place_id) {
            return Err(Error::invalid(format!("{pointer}/key/placeId")));
        }
        let item = Item::load(db, key.item_id).await?;
        if qty < 0 || !wire::quantity(&qty, i64::from(item.scale)) {
            return Err(Error::at("UNREPRESENTABLE_QTY", format!("{pointer}/qty")));
        }
        let trace_qty = if key.unit_id.is_some() && qty == 0 {
            Qty::from(1)
        } else {
            qty.clone()
        };
        ledger::trace_revision(db, &item, key.lot_id, key.unit_id, &trace_qty, &pointer).await?;
        if qty == 0 {
            continue;
        }
        if let Some(unit) = key.unit_id
            && (!target_serials.insert(unit)
                || sqlx::query_scalar::<_, bool>(
                    "SELECT EXISTS(
                SELECT 1 FROM allocation a LEFT JOIN opening_revision r ON r.event_id=a.event_id
                WHERE a.tracked_unit_id=$1 AND r.room_id IS DISTINCT FROM $2)",
                )
                .bind(unit)
                .bind(room_id)
                .fetch_one(&mut *db)
                .await?)
        {
            return Err(Error::code("IDENTITY_CONFLICT"));
        }
        target.insert(key, qty);
    }
    let scope = if covered.is_empty() {
        BTreeSet::from([room_id])
    } else {
        covered
    };
    let mut plan = Plan::new("opening", actor, now, now, &scope);
    let keys: BTreeSet<_> = before.keys().chain(target.keys()).collect();
    let zero = Qty::from(0);
    for key in keys {
        let delta = target.get(key).unwrap_or(&zero) - before.get(key).unwrap_or(&zero);
        if delta == 0 {
            continue;
        }
        let damage = if key.condition == "damaged" && delta < 0 {
            opening_damage(db, key, -&delta, now).await?
        } else {
            vec![]
        };
        plan.lines.push(
            ledger::base_line(
                db,
                key.clone(),
                delta,
                damage,
                "opening",
                submitted_indices
                    .get(key)
                    .map(|index| format!("/targets/{index}"))
                    .unwrap_or_default(),
            )
            .await?,
        );
    }
    let posted = plan.post(db, acl).await?;
    let rows = |map: BTreeMap<Key, Qty>| {
        json!(
            map.into_iter()
                .map(|(key, qty)| json!({"key":key,"qty":wire::decimal(&qty)}))
                .collect::<Vec<_>>()
        )
    };
    sqlx::query("INSERT INTO opening_revision (event_id,room_id,basis_revision,before_rows,target_rows) VALUES ($1,$2,$3,$4,$5)")
        .bind(posted.event("eventId")).bind(room.id).bind(room.revision).bind(rows(before)).bind(rows(target))
        .execute(&mut *db).await?;
    Ok(
        json!({"roomId":room_id,"revision":room.revision+1,"eventId":posted["eventId"],"effectiveAt":posted["effectiveAt"]}),
    )
}

pub async fn go_live(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    id: Uuid,
    expected: i64,
    places: &BTreeSet<Uuid>,
) -> Result<Value> {
    let room = acl.visible_place(id)?;
    version(room.revision, expected)?;
    if places.is_empty() {
        acl.require("commission", &BTreeSet::from([id]))?;
    } else {
        acl.require("commission", places)?;
    }
    if room.kind != "room" || room.retired {
        return Err(Error::code("PLACE_INELIGIBLE"));
    }
    if room.phase.as_deref() != Some("commissioning") {
        return Err(Error::code("ROOM_PHASE"));
    }
    if !sqlx::query_scalar::<_, bool>(
        "SELECT EXISTS(SELECT 1 FROM opening_revision WHERE room_id=$1)",
    )
    .bind(id)
    .fetch_one(&mut *db)
    .await?
    {
        return Err(Error::code("DEPENDENCY"));
    }
    db::bump_places_except(
        db,
        acl,
        &places.iter().copied().chain([id]).collect(),
        Some(id),
    )
    .await?;
    sqlx::query("UPDATE place SET phase='live',live_at=$2,revision=revision+1 WHERE id=$1")
        .bind(id)
        .bind(now)
        .execute(&mut *db)
        .await?;
    sqlx::query("INSERT INTO audit (actor_id,at,object_type,object_key,action,evidence) VALUES ($1,$2,'room',$3,'go_live',$4)")
        .bind(actor).bind(now).bind(id.to_string()).bind(json!({"revision":expected+1})).execute(db).await?;
    Ok(json!({"id":id,"revision":expected+1,"phase":"live","liveAt":wire::timestamp(now)}))
}
