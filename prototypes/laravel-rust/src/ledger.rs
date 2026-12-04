use std::collections::{BTreeMap, BTreeSet};

use chrono_tz::America::New_York;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection, Row};
use uuid::Uuid;

use crate::{
    catalog::{self, Item, Lot},
    db::{self, Acl},
    error::{Error, Result},
    media,
    wire::{self, Date, Input, Instant, Qty},
};

#[derive(Clone, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize, FromRow)]
#[serde(rename_all = "camelCase")]
pub struct Key {
    pub place_id: Uuid,
    pub item_id: Uuid,
    pub condition: String,
    pub lot_id: Option<Uuid>,
    #[sqlx(rename = "tracked_unit_id")]
    pub unit_id: Option<Uuid>,
}

impl Key {
    pub fn from_input(row: &Value) -> Self {
        serde_json::from_value(row.clone()).expect("normalized holding key")
    }
    pub fn submitted_indices(input: &Value, field: &str) -> BTreeMap<Self, usize> {
        input
            .array(field)
            .iter()
            .enumerate()
            .map(|(index, row)| (Self::from_input(&row["key"]), index))
            .collect()
    }
}

#[derive(Debug, Clone)]
pub struct Use {
    pub arrival: i64,
    pub qty: Qty,
    pub reverses: Option<i64>,
    pub pointer: String,
}

impl Use {
    pub fn requested(row: &Value, submitted: &Value, field: &str) -> Vec<Self> {
        let indexes: BTreeMap<_, _> = submitted
            .array("damageFrom")
            .iter()
            .enumerate()
            .map(|(index, use_)| (use_.event("deltaId"), index))
            .collect();
        row.array("damageFrom")
            .iter()
            .map(|entry| {
                let arrival = entry.event("deltaId");
                let pointer = if field.is_empty() {
                    String::new()
                } else {
                    format!("{field}/{}", indexes[&arrival])
                };
                Self {
                    arrival,
                    qty: entry.number("qty"),
                    reverses: None,
                    pointer,
                }
            })
            .collect()
    }
}

fn damage_shape(condition: &str, delta: &Qty, portions: &[Use], field: &str) -> Result<()> {
    let valid = if condition == "damaged" && delta < &Qty::from(0) {
        let sum: Qty = portions.iter().map(|row| &row.qty).sum();
        sum == -delta && portions.iter().all(|row| row.qty > 0)
    } else {
        portions.is_empty()
    };
    if valid {
        Ok(())
    } else {
        Err(Error::at("ALLOCATION_MISMATCH", field))
    }
}

#[derive(Debug, Clone)]
pub struct Leg {
    pub key: Key,
    pub qty: Qty,
    pub damage_from: Vec<Use>,
}

impl Leg {
    pub fn new(key: Key, qty: Qty) -> Self {
        Self {
            key,
            qty,
            damage_from: vec![],
        }
    }
}

#[derive(Debug, Clone)]
pub struct Obligation {
    pub id: Uuid,
    pub qty: Qty,
    pub outcome: String,
    pub new_origin: Option<Uuid>,
}

#[derive(Debug, Clone)]
pub struct Allocation {
    pub lot: Option<Uuid>,
    pub lot_revision: Option<i64>,
    pub unit: Option<Uuid>,
    pub qty: Qty,
    pub legs: Vec<Leg>,
    pub loan: Option<Obligation>,
}

#[derive(Debug, Clone)]
pub struct Line {
    pub item: Uuid,
    pub entry_unit: String,
    pub entered: Qty,
    pub factor: Qty,
    pub base: Qty,
    pub purpose: String,
    pub expiry_confirmed: bool,
    pub pointer: String,
    pub allocations: Vec<Allocation>,
}

pub struct Plan {
    pub kind: &'static str,
    pub actor: Uuid,
    pub approver: Option<Uuid>,
    pub workflow: Value,
    pub effective: Instant,
    pub recorded: Instant,
    pub places: BTreeSet<Uuid>,
    pub original: Option<i64>,
    pub note: Option<String>,
    pub reason: Option<String>,
    pub replacement: Option<i64>,
    pub donor: Option<Uuid>,
    pub declared: Option<(Qty, String)>,
    pub checkout: Option<(Uuid, Option<Date>)>,
    pub recovery: Option<Recovery>,
    pub expired: BTreeSet<Uuid>,
    pub evidence: Vec<Value>,
    pub lines: Vec<Line>,
}

pub struct Recovery {
    pub unit: Uuid,
    pub loan: Option<Uuid>,
    pub origin: Uuid,
    pub to: Uuid,
    pub state: String,
}

#[derive(FromRow)]
pub struct LoanTrace {
    pub checkout_id: i64,
    pub member_id: Uuid,
    pub item_id: Uuid,
    pub lot_id: Option<Uuid>,
    pub tracked_unit_id: Option<Uuid>,
    pub source_place_id: Uuid,
    pub remaining: Qty,
    pub effective_at: Instant,
}

pub async fn loan_trace(db: &mut PgConnection, id: Uuid) -> Result<LoanTrace> {
    sqlx::query_as("SELECT la.checkout_id,l.member_id,a.item_id,a.lot_id,a.tracked_unit_id,la.source_place_id,
        la.remaining::numeric,e.effective_at FROM loan_allocation la JOIN loan l USING (checkout_id)
        JOIN event e ON e.id=la.checkout_id
        JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no)=(la.checkout_id,la.line_no,la.allocation_no)
        WHERE la.id=$1").bind(id).fetch_optional(db).await?.ok_or_else(|| Error::code("NOT_FOUND"))
}

impl Plan {
    pub fn new(
        kind: &'static str,
        actor: Uuid,
        recorded: Instant,
        effective: Instant,
        places: &BTreeSet<Uuid>,
    ) -> Self {
        Self {
            kind,
            actor,
            approver: None,
            workflow: Value::Null,
            effective,
            recorded,
            places: places.clone(),
            original: None,
            note: None,
            reason: None,
            replacement: None,
            donor: None,
            declared: None,
            checkout: None,
            recovery: None,
            expired: BTreeSet::new(),
            evidence: vec![],
            lines: vec![],
        }
    }

    fn effects(&self) -> impl Iterator<Item = (&Line, &Leg)> {
        self.lines.iter().flat_map(|line| {
            line.allocations
                .iter()
                .flat_map(move |a| a.legs.iter().map(move |leg| (line, leg)))
        })
    }

    pub async fn post(&self, db: &mut PgConnection, acl: &Acl) -> Result<Value> {
        let evidence = self.guard_evidence(db).await?;
        self.post_guarded(db, acl, &evidence).await
    }

    pub async fn guard_evidence<'a>(
        &'a self,
        db: &mut PgConnection,
    ) -> Result<Vec<media::Evidence<'a>>> {
        media::guard_evidence(db, self.actor, &self.evidence).await
    }

    pub async fn post_guarded(
        &self,
        db: &mut PgConnection,
        acl: &Acl,
        evidence: &[media::Evidence<'_>],
    ) -> Result<Value> {
        let projection = self.validate_physical(db).await?;
        if !evidence.is_empty() {
            self.validate_prefixes(db).await?;
            media::validate_evidence(self.recorded, evidence).await?;
        }
        let mut context = json!({"expiredLotIds":self.expired,"replacesCorrectionId":self.replacement.map(|e|e.to_string())});
        if let Some(workflow) = self.workflow.as_object() {
            context.as_object_mut().unwrap().extend(workflow.clone());
        }
        let (declared, currency) = self
            .declared
            .as_ref()
            .map(|(q, c)| (Some(q), Some(c)))
            .unwrap_or_default();
        let id: i64 = sqlx::query_scalar("INSERT INTO event (kind,effective_at,recorded_at,actor_id,original_id,approver_id,
            reason,note,context,donor_id,declared_value,currency) VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12) RETURNING id")
            .bind(self.kind).bind(self.effective).bind(self.recorded).bind(self.actor).bind(self.original).bind(self.approver)
            .bind(&self.reason).bind(&self.note).bind(&context).bind(self.donor).bind(declared).bind(currency)
            .fetch_one(&mut *db).await?;
        if let Some((member, due)) = self.checkout {
            sqlx::query("INSERT INTO loan (checkout_id,member_id,due_on) VALUES ($1,$2,$3)")
                .bind(id)
                .bind(member)
                .bind(due)
                .execute(&mut *db)
                .await?;
        }
        for place in &self.places {
            let path: Vec<_> = acl
                .ancestry(*place)
                .into_iter()
                .rev()
                .map(|id| {
                    let place = &acl.places[&id];
                    json!({"id":place.id,"code":place.code,"label":place.label})
                })
                .collect();
            sqlx::query(
                "INSERT INTO event_place (event_id,place_id,path_at_post) VALUES ($1,$2,$3)",
            )
            .bind(id)
            .bind(place)
            .bind(json!(path))
            .execute(&mut *db)
            .await?;
        }
        let mut holdings = BTreeMap::new();
        for key in projection.keys() {
            let holding: i64 = sqlx::query_scalar("INSERT INTO holding (place_id,item_id,lot_id,tracked_unit_id,condition)
                VALUES ($1,$2,$3,$4,$5) ON CONFLICT (item_id,place_id,lot_id,tracked_unit_id,condition)
                DO UPDATE SET qty=holding.qty RETURNING id")
                .bind(key.place_id).bind(key.item_id).bind(key.lot_id).bind(key.unit_id).bind(&key.condition).fetch_one(&mut *db).await?;
            holdings.insert(key.clone(), holding);
        }
        let mut arrival_ids = BTreeSet::new();
        let mut loan_ids = BTreeSet::new();
        let mut serials = BTreeSet::new();
        for (line_index, line) in self.lines.iter().enumerate() {
            let n = line_index as i32 + 1;
            sqlx::query("INSERT INTO event_line (event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose,expiry_confirmed)
                VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9)")
                .bind(id).bind(n).bind(line.item).bind(&line.entry_unit).bind(&line.entered).bind(&line.factor)
                .bind(&line.base).bind(&line.purpose).bind(line.expiry_confirmed).execute(&mut *db).await?;
            for (index, allocation) in line.allocations.iter().enumerate() {
                let a = index as i32 + 1;
                sqlx::query("INSERT INTO allocation (event_id,line_no,allocation_no,item_id,lot_id,lot_revision,tracked_unit_id,qty)
                    VALUES ($1,$2,$3,$4,$5,$6,$7,$8)")
                    .bind(id).bind(n).bind(a).bind(line.item).bind(allocation.lot).bind(allocation.lot_revision)
                    .bind(allocation.unit).bind(&allocation.qty).execute(&mut *db).await?;
                serials.extend(allocation.unit);
                for leg in &allocation.legs {
                    let effect: i64 = sqlx::query_scalar("INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
                        VALUES ($1,$2,$3,$4,$5,$6) RETURNING id")
                        .bind(id).bind(n).bind(a).bind(self.effective).bind(holdings[&leg.key]).bind(&leg.qty).fetch_one(&mut *db).await?;
                    for portion in &leg.damage_from {
                        sqlx::query("INSERT INTO damage_use (effect_id,arrival_id,reverses_debit_id,qty) VALUES ($1,$2,$3,$4)")
                            .bind(effect).bind(portion.arrival).bind(portion.reverses).bind(&portion.qty).execute(&mut *db).await?;
                        arrival_ids.insert(portion.arrival);
                    }
                }
                if let Some(loan) = &allocation.loan {
                    if let Some(origin) = loan.new_origin {
                        sqlx::query("INSERT INTO loan_allocation (id,checkout_id,line_no,allocation_no,source_place_id,lent,remaining)
                            VALUES ($1,$2,$3,$4,$5,$6,0)").bind(loan.id).bind(id).bind(n).bind(a)
                            .bind(origin).bind(&loan.qty).execute(&mut *db).await?;
                    }
                    sqlx::query("INSERT INTO loan_delta (event_id,line_no,allocation_no,loan_allocation_id,outcome,qty)
                        VALUES ($1,$2,$3,$4,$5,$6)").bind(id).bind(n).bind(a).bind(loan.id).bind(&loan.outcome)
                        .bind(&loan.qty).execute(&mut *db).await?;
                    loan_ids.insert(loan.id);
                }
            }
        }
        if let Some(recovery) = &self.recovery {
            sqlx::query("INSERT INTO custody_recovery (event_id,tracked_unit_id,source_event_id,loan_allocation_id,origin_id,destination_id,from_state)
                VALUES ($1,$2,$3,$4,$5,$6,$7)").bind(id).bind(recovery.unit).bind(self.original).bind(recovery.loan)
                .bind(recovery.origin).bind(recovery.to).bind(&recovery.state).execute(&mut *db).await?;
        }
        self.check_prefixes(
            db,
            holdings.values().copied().collect(),
            &arrival_ids,
            &loan_ids,
        )
        .await?;
        for unit in serials {
            rebuild_serial(db, unit).await?;
        }
        for positive in [false, true] {
            for (key, qty) in &projection {
                if (qty > &Qty::from(0)) == positive {
                    sqlx::query("UPDATE holding SET qty=$2 WHERE id=$1")
                        .bind(holdings[key])
                        .bind(qty)
                        .execute(&mut *db)
                        .await?;
                }
            }
        }
        for loan in loan_ids {
            sqlx::query("UPDATE loan_allocation SET remaining=(SELECT sum(qty) FROM loan_delta WHERE loan_allocation_id=$1) WHERE id=$1")
                .bind(loan).execute(&mut *db).await?;
        }
        media::associate(db, self.actor, id, self.recorded, evidence).await?;
        if self.kind != "provenance" {
            db::bump_places(db, acl, &self.places).await?;
        }
        sqlx::query(
            "INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
            VALUES ($1,$2,'event',$3,'post',$4,$5)",
        )
        .bind(self.actor)
        .bind(self.recorded)
        .bind(id.to_string())
        .bind(id)
        .bind(context)
        .execute(&mut *db)
        .await?;
        posted(db, id).await
    }

    fn net_effects(&self) -> BTreeMap<Key, (Qty, BTreeMap<i64, Qty>)> {
        let mut effects = BTreeMap::<Key, (Qty, BTreeMap<i64, Qty>)>::new();
        for (_, leg) in self.effects() {
            let (delta, damage) = effects.entry(leg.key.clone()).or_default();
            *delta += &leg.qty;
            for portion in &leg.damage_from {
                *damage.entry(portion.arrival).or_default() += &portion.qty;
            }
        }
        for (_, damage) in effects.values_mut() {
            damage.retain(|_, qty| *qty != 0);
        }
        effects
    }

    fn net_loans(&self) -> BTreeMap<Uuid, Qty> {
        let mut loans = BTreeMap::<Uuid, Qty>::new();
        for obligation in self
            .lines
            .iter()
            .flat_map(|line| &line.allocations)
            .filter_map(|allocation| allocation.loan.as_ref())
        {
            *loans.entry(obligation.id).or_default() += &obligation.qty;
        }
        loans
    }

    pub async fn approval_basis(
        &self,
        db: &mut PgConnection,
        acl: &Acl,
        input_digest: &str,
    ) -> Result<Value> {
        let mut rows = Vec::new();
        let mut holding_basis = Vec::new();
        let mut places = if self.kind == "count" {
            self.places.clone()
        } else {
            BTreeSet::new()
        };
        for (key, (delta, sources)) in self.net_effects() {
            if delta == 0 && sources.is_empty() {
                continue;
            }
            places.insert(key.place_id);
            let damage: Vec<_> = sources
                .into_iter()
                .map(|(id, qty)| json!({"deltaId":id.to_string(),"qty":wire::decimal(&qty)}))
                .collect();
            let (qty, lot) = holding_basis_row(db, &key).await?;
            rows.push(json!({"key":key,"delta":wire::decimal(&delta),"damageFrom":damage}));
            holding_basis.push(json!({"key":key,"qty":wire::decimal(&qty),"lotRevision":lot}));
        }
        let scope: Vec<_> = places
            .into_iter()
            .map(|place| json!({"placeId":place,"revision":acl.places[&place].revision}))
            .collect();
        let mut loan_basis = Vec::new();
        for (id, delta) in self.net_loans() {
            let remaining = loan_trace(db, id).await?.remaining;
            loan_basis.push(json!({"loanAllocationId":id,"remaining":wire::decimal(&remaining),"delta":wire::decimal(&delta)}));
        }
        Ok(
            json!({"inputDigest":input_digest,"effectiveAt":wire::timestamp(self.effective),"scope":scope,"rows":rows,
            "holdingBasis":holding_basis,"loanBasis":loan_basis}),
        )
    }

    pub async fn preflight(&self, db: &mut PgConnection) -> Result<()> {
        self.validate_physical(db).await?;
        self.validate_prefixes(db).await?;
        let evidence = self.guard_evidence(db).await?;
        media::validate_evidence(self.recorded, &evidence).await
    }

    async fn validate_prefixes(&self, db: &mut PgConnection) -> Result<()> {
        let mut arrivals = BTreeMap::<i64, Qty>::new();
        let mut serial = BTreeMap::<Uuid, Vec<SerialStep>>::new();
        for (index, (key, (delta, uses))) in self.net_effects().into_iter().enumerate() {
            let holding: Option<i64> = sqlx::query_scalar(
                "SELECT id FROM holding WHERE place_id=$1 AND item_id=$2 AND condition=$3
                AND lot_id IS NOT DISTINCT FROM $4 AND tracked_unit_id IS NOT DISTINCT FROM $5",
            )
            .bind(key.place_id)
            .bind(key.item_id)
            .bind(&key.condition)
            .bind(key.lot_id)
            .bind(key.unit_id)
            .fetch_optional(&mut *db)
            .await?;
            let bad: bool = sqlx::query_scalar("WITH effects AS (
                SELECT effective_at,event_id,sum(qty) AS qty FROM stock_delta WHERE holding_id=$1 GROUP BY effective_at,event_id
                UNION ALL SELECT $2,9223372036854775807,$3::numeric),
                prefix AS (SELECT sum(qty) OVER (ORDER BY effective_at,event_id) AS qty FROM effects)
                SELECT EXISTS(SELECT 1 FROM prefix WHERE qty<0)")
                .bind(holding).bind(self.effective).bind(&delta).fetch_one(&mut *db).await?;
            if bad {
                return Err(self.prefix_error());
            }
            for (arrival, qty) in uses {
                *arrivals.entry(arrival).or_default() += qty;
            }
            if let Some(unit) = key.unit_id {
                let position = holding.unwrap_or(-1 - index as i64);
                serial.entry(unit).or_default().push((
                    self.effective,
                    i64::MAX,
                    self.kind.to_owned(),
                    Some(position),
                    None,
                    delta,
                ));
            }
        }
        for (arrival, qty) in arrivals {
            let bad: bool = sqlx::query_scalar("WITH effects AS (
                SELECT sd.effective_at,sd.event_id,sum(du.qty) qty FROM damage_use du JOIN stock_delta sd ON sd.id=du.effect_id
                WHERE du.arrival_id=$1 GROUP BY sd.effective_at,sd.event_id
                UNION ALL SELECT $2,9223372036854775807,$3::numeric),
                prefix AS (SELECT sum(qty) OVER (ORDER BY effective_at,event_id) qty FROM effects)
                SELECT EXISTS(SELECT 1 FROM prefix,stock_delta a WHERE a.id=$1 AND (prefix.qty<0 OR prefix.qty>a.qty))")
                .bind(arrival).bind(self.effective).bind(qty).fetch_one(&mut *db).await?;
            if bad {
                return Err(Error::code("DEPENDENCY"));
            }
        }
        for (id, qty) in self.net_loans() {
            let bad: bool = sqlx::query_scalar("WITH effects AS (
                SELECT e.effective_at,e.id AS event_id,sum(d.qty) qty FROM loan_delta d JOIN event e ON e.id=d.event_id
                WHERE d.loan_allocation_id=$1 GROUP BY e.effective_at,e.id
                UNION ALL SELECT $2,9223372036854775807,$3::numeric),
                prefix AS (SELECT sum(qty) OVER (ORDER BY effective_at,event_id) qty FROM effects)
                SELECT EXISTS(SELECT 1 FROM prefix,loan_allocation a WHERE a.id=$1 AND (prefix.qty<0 OR prefix.qty>a.lent))")
                .bind(id).bind(self.effective).bind(qty).fetch_one(&mut *db).await?;
            if bad {
                return Err(self.prefix_error());
            }
        }
        for allocation in self.lines.iter().flat_map(|line| &line.allocations) {
            if let (Some(unit), Some(loan)) = (allocation.unit, &allocation.loan) {
                serial.entry(unit).or_default().push((
                    self.effective,
                    i64::MAX,
                    self.kind.to_owned(),
                    None,
                    Some(loan.id),
                    loan.qty.clone(),
                ));
            }
        }
        for (unit, mut candidate) in serial {
            candidate.extend(serial_steps(db, unit).await?);
            candidate.sort_by_key(|step| (step.0, step.1));
            serial_intervals(&candidate)?;
        }
        Ok(())
    }

    fn prefix_error(&self) -> Error {
        Error::code(if self.kind == "reverse" {
            "DEPENDENCY"
        } else {
            "NEGATIVE_PREFIX"
        })
    }

    async fn validate_physical(&self, db: &mut PgConnection) -> Result<BTreeMap<Key, Qty>> {
        let mut consumed = BTreeMap::<i64, Qty>::new();
        for (_, leg) in self.effects() {
            for portion in &leg.damage_from {
                let row = sqlx::query_as::<_, DamageSource>(
                    "SELECT sd.effective_at,sd.qty::numeric,h.place_id,h.item_id,h.condition,h.lot_id,h.tracked_unit_id,
                        EXISTS(SELECT 1 FROM damage_use WHERE effect_id=sd.id AND qty<0),
                        sd.qty-coalesce((SELECT sum(u.qty) FROM damage_use u WHERE u.arrival_id=sd.id),0)
                     FROM stock_delta sd JOIN holding h ON h.id=sd.holding_id WHERE sd.id=$1",
                ).bind(portion.arrival).fetch_optional(&mut *db).await?;
                let Some((
                    date,
                    qty,
                    place_id,
                    item_id,
                    condition,
                    lot_id,
                    unit_id,
                    restoration,
                    available,
                )) = row
                else {
                    return Err(Error::code("NOT_FOUND"));
                };
                let amount = consumed.entry(portion.arrival).or_default();
                *amount += &portion.qty;
                if date > self.effective
                    || qty <= 0
                    || restoration
                    || leg.key
                        != (Key {
                            place_id,
                            item_id,
                            condition,
                            lot_id,
                            unit_id,
                        })
                    || portion.qty > 0 && *amount > available
                {
                    return Err(Error::at("DEPENDENCY", &portion.pointer));
                }
            }
        }
        let mut balances: BTreeMap<Key, (Qty, Qty)> = BTreeMap::new();
        for (line, leg) in self.effects() {
            if !balances.contains_key(&leg.key) {
                let locked: Option<Qty> = sqlx::query_scalar("SELECT qty::numeric FROM holding
                    WHERE place_id=$1 AND item_id=$2 AND condition=$3 AND lot_id IS NOT DISTINCT FROM $4
                    AND tracked_unit_id IS NOT DISTINCT FROM $5 FOR UPDATE")
                    .bind(leg.key.place_id).bind(leg.key.item_id).bind(&leg.key.condition).bind(leg.key.lot_id).bind(leg.key.unit_id)
                    .fetch_optional(&mut *db).await?;
                let qty = locked.unwrap_or_default();
                balances.insert(leg.key.clone(), (qty.clone(), qty));
            }
            let (gross, net) = balances.get_mut(&leg.key).unwrap();
            if leg.qty < 0 {
                *gross += &leg.qty;
                if *gross < 0 {
                    return Err(if self.kind == "reverse" {
                        Error::code("DEPENDENCY")
                    } else {
                        Error::at("INSUFFICIENT_STOCK", &line.pointer)
                    });
                }
            }
            *net += &leg.qty;
        }
        let result: BTreeMap<_, _> = balances
            .into_iter()
            .map(|(key, (_, net))| (key, net))
            .collect();
        if result
            .iter()
            .any(|(key, qty)| key.unit_id.is_some() && qty > &Qty::from(1))
        {
            return Err(Error::code("IDENTITY_CONFLICT"));
        }
        if result.values().any(|qty| !wire::quantity(qty, 6)) {
            return Err(Error::code("UNREPRESENTABLE_QTY"));
        }
        Ok(result)
    }

    async fn check_prefixes(
        &self,
        db: &mut PgConnection,
        holdings: Vec<i64>,
        arrivals: &BTreeSet<i64>,
        loans: &BTreeSet<Uuid>,
    ) -> Result<()> {
        let physical: bool = sqlx::query_scalar("SELECT EXISTS (
            SELECT 1 FROM (SELECT sum(sum(qty)) OVER (PARTITION BY holding_id ORDER BY effective_at,event_id) AS balance
            FROM stock_delta WHERE holding_id=ANY($1) GROUP BY holding_id,effective_at,event_id) q WHERE balance<0)")
            .bind(holdings).fetch_one(&mut *db).await?;
        let damage: bool = sqlx::query_scalar("SELECT EXISTS (
            SELECT 1 FROM (SELECT du.arrival_id, sum(sum(du.qty)) OVER (PARTITION BY du.arrival_id
            ORDER BY sd.effective_at,sd.event_id) AS balance FROM damage_use du JOIN stock_delta sd ON sd.id=du.effect_id
            WHERE du.arrival_id=ANY($1) GROUP BY du.arrival_id,sd.effective_at,sd.event_id) q JOIN stock_delta a ON a.id=q.arrival_id
            WHERE q.balance < 0 OR q.balance > a.qty)")
            .bind(Vec::from_iter(arrivals.iter().copied())).fetch_one(&mut *db).await?;
        let loan: bool = sqlx::query_scalar("SELECT EXISTS (
            SELECT 1 FROM (SELECT d.loan_allocation_id, sum(sum(d.qty)) OVER (PARTITION BY d.loan_allocation_id
            ORDER BY e.effective_at,e.id) AS balance FROM loan_delta d JOIN event e ON e.id=d.event_id
            WHERE d.loan_allocation_id=ANY($1) GROUP BY d.loan_allocation_id,e.effective_at,e.id) q
            JOIN loan_allocation la ON la.id=q.loan_allocation_id WHERE q.balance<0 OR q.balance>la.lent)")
            .bind(Vec::from_iter(loans.iter().copied())).fetch_one(db).await?;
        if damage {
            return Err(Error::code("DEPENDENCY"));
        }
        if physical || loan {
            return Err(Error::code(if self.kind == "reverse" {
                "DEPENDENCY"
            } else {
                "NEGATIVE_PREFIX"
            }));
        }
        Ok(())
    }
}

// A source carries the complete allocation identity used by stock projection.
pub async fn holding_basis_row(db: &mut PgConnection, key: &Key) -> Result<(Qty, Option<i64>)> {
    Ok(sqlx::query_as(
        "SELECT
        COALESCE((SELECT qty::numeric FROM holding WHERE place_id=$1 AND item_id=$2 AND condition=$3
            AND lot_id IS NOT DISTINCT FROM $4 AND tracked_unit_id IS NOT DISTINCT FROM $5),0),
        (SELECT max(revision) FROM lot_revision WHERE lot_id=$4)",
    )
    .bind(key.place_id)
    .bind(key.item_id)
    .bind(&key.condition)
    .bind(key.lot_id)
    .bind(key.unit_id)
    .fetch_one(db)
    .await?)
}

type DamageSource = (
    Instant,
    Qty,
    Uuid,
    Uuid,
    String,
    Option<Uuid>,
    Option<Uuid>,
    bool,
    Qty,
);

pub async fn posted(db: &mut PgConnection, id: i64) -> Result<Value> {
    let row = sqlx::query(
        "SELECT kind,effective_at,recorded_at,business_date,original_id,context,
        (SELECT count(*) FROM event_line WHERE event_id=e.id) AS lines FROM event e WHERE id=$1",
    )
    .bind(id)
    .fetch_optional(&mut *db)
    .await?
    .ok_or_else(|| Error::code("NOT_FOUND"))?;
    let places: Vec<Uuid> =
        sqlx::query_scalar("SELECT place_id FROM event_place WHERE event_id=$1 ORDER BY place_id")
            .bind(id)
            .fetch_all(&mut *db)
            .await?;
    let loans: Vec<Uuid> = sqlx::query_scalar("SELECT loan_allocation_id FROM loan_delta WHERE event_id=$1 ORDER BY line_no,allocation_no")
        .bind(id).fetch_all(&mut *db).await?;
    let attachments: Vec<Uuid> = sqlx::query_scalar(
        "SELECT id FROM attachment WHERE event_id=$1 AND NOT detached ORDER BY id",
    )
    .bind(id)
    .fetch_all(&mut *db)
    .await?;
    let context: Value = row.try_get("context")?;
    let expired = context
        .get("expiredLotIds")
        .cloned()
        .unwrap_or_else(|| json!([]));
    Ok(
        json!({"eventId":id.to_string(),"kind":row.try_get::<String,_>("kind")?,
        "effectiveAt":wire::timestamp(row.try_get("effective_at")?),"recordedAt":wire::timestamp(row.try_get("recorded_at")?),
        "businessDate":row.try_get::<Date,_>("business_date")?.to_string(),"originalId":row.try_get::<Option<i64>,_>("original_id")?.map(|e|e.to_string()),
        "lineCount":row.try_get::<i64,_>("lines")?,"placeIds":places,"loanAllocationIds":loans,
        "attachmentIds":attachments,"expiredLotIds":expired}),
    )
}

#[derive(Clone, Copy, Debug, Eq, PartialEq, Ord, PartialOrd)]
enum Position {
    Physical(i64),
    Loan(Uuid),
}

type SerialStep = (Instant, i64, String, Option<i64>, Option<Uuid>, Qty);

async fn serial_steps(db: &mut PgConnection, unit: Uuid) -> Result<Vec<SerialStep>> {
    Ok(sqlx::query_as("SELECT e.effective_at,e.id,e.kind,x.holding_id,x.loan_id,x.qty
        FROM event e JOIN (
            SELECT sd.event_id,sd.holding_id,NULL::uuid AS loan_id,sum(sd.qty) AS qty FROM stock_delta sd
            JOIN holding h ON h.id=sd.holding_id WHERE h.tracked_unit_id=$1 GROUP BY sd.event_id,sd.holding_id
            UNION ALL
            SELECT d.event_id,NULL,d.loan_allocation_id,sum(d.qty) FROM loan_delta d
            JOIN allocation a USING(event_id,line_no,allocation_no)
            WHERE a.tracked_unit_id=$1 GROUP BY d.event_id,d.loan_allocation_id
        ) x ON x.event_id=e.id ORDER BY e.effective_at,e.id")
        .bind(unit).fetch_all(db).await?)
}

type Interval = (i64, Option<i64>, Position);

fn serial_intervals(steps: &[SerialStep]) -> Result<Vec<Interval>> {
    let mut quantities = BTreeMap::<Position, Qty>::new();
    let mut intervals = Vec::new();
    let mut active: Option<(i64, Position)> = None;
    let mut seen = false;
    for group in steps.chunk_by(|a, b| a.1 == b.1) {
        let (_, id, kind, _, _, _) = &group[0];
        for (_, _, _, holding, loan, qty) in group {
            let position = holding
                .map(Position::Physical)
                .unwrap_or_else(|| Position::Loan(loan.unwrap()));
            *quantities.entry(position).or_default() += qty;
        }
        quantities.retain(|_, qty| *qty != 0);
        if quantities.len() > 1 || quantities.values().any(|qty| *qty != 1) {
            return Err(Error::code("IDENTITY_CONFLICT"));
        }
        let next = quantities.first_key_value().map(|(position, _)| *position);
        if active.map(|(_, position)| position) == next {
            continue;
        }
        if active.is_none()
            && next.is_some()
            && seen
            && !matches!(kind.as_str(), "reverse" | "opening" | "custody_recovery")
        {
            return Err(Error::code("DEPENDENCY"));
        }
        if let Some((start, position)) = active.take() {
            intervals.push((start, Some(*id), position));
        }
        if let Some(position) = next {
            seen = true;
            active = Some((*id, position));
        }
    }
    if let Some((start, position)) = active {
        intervals.push((start, None, position));
    }
    Ok(intervals)
}

async fn rebuild_serial(db: &mut PgConnection, unit: Uuid) -> Result<()> {
    let steps = serial_steps(db, unit).await?;
    let intervals = serial_intervals(&steps)?;
    sqlx::query("DELETE FROM serial_presence WHERE tracked_unit_id=$1")
        .bind(unit)
        .execute(&mut *db)
        .await?;
    for (start, end, position) in intervals {
        let (holding, loan) = match position {
            Position::Physical(id) => (Some(id), None),
            Position::Loan(id) => (None, Some(id)),
        };
        sqlx::query("INSERT INTO serial_presence (tracked_unit_id,from_event_id,to_event_id,ord_span,holding_id,loan_allocation_id)
            SELECT $1,s.id,t.id,numrange(
                extract(epoch FROM s.effective_at)*1000000*10000000000000000000+s.id,
                extract(epoch FROM t.effective_at)*1000000*10000000000000000000+t.id,'[)'),$4,$5
            FROM event s LEFT JOIN event t ON t.id=$3 WHERE s.id=$2")
            .bind(unit).bind(start).bind(end).bind(holding).bind(loan).execute(&mut *db).await?;
    }
    Ok(())
}

pub async fn trace_revision(
    db: &mut PgConnection,
    item: &Item,
    lot: Option<Uuid>,
    unit: Option<Uuid>,
    qty: &Qty,
    pointer: &str,
) -> Result<Option<Lot>> {
    let mismatch = || Error::at("ALLOCATION_MISMATCH", pointer);
    match (item.tracking.as_str(), lot, unit) {
        ("none", None, None) => Ok(None),
        ("lot", Some(lot), None) => {
            let lot = Lot::load(db, lot).await?;
            if lot.item_id != item.id {
                return Err(mismatch());
            }
            Ok(Some(lot))
        }
        ("serial", None, Some(unit)) if qty == &Qty::from(1) => {
            let owner: Uuid = sqlx::query_scalar("SELECT item_id FROM tracked_unit WHERE id=$1")
                .bind(unit)
                .fetch_optional(db)
                .await?
                .ok_or_else(|| Error::code("NOT_FOUND"))?;
            if owner != item.id {
                return Err(mismatch());
            }
            Ok(None)
        }
        _ => Err(mismatch()),
    }
}

pub async fn base_line(
    db: &mut PgConnection,
    key: Key,
    delta: Qty,
    damage_from: Vec<Use>,
    purpose: &str,
    pointer: String,
) -> Result<Line> {
    let item = Item::load(db, key.item_id).await?;
    let qty = delta.abs();
    if !wire::quantity(&qty, i64::from(item.scale)) {
        return Err(Error::at("UNREPRESENTABLE_QTY", &pointer));
    }
    let lot = trace_revision(db, &item, key.lot_id, key.unit_id, &qty, &pointer).await?;
    let damage_field = if pointer.is_empty() {
        String::new()
    } else {
        format!("{pointer}/damageFrom")
    };
    damage_shape(&key.condition, &delta, &damage_from, &damage_field)?;
    Ok(Line {
        item: key.item_id,
        entry_unit: item.base_unit,
        entered: qty.clone(),
        factor: Qty::from(1),
        base: qty.clone(),
        purpose: purpose.to_owned(),
        expiry_confirmed: false,
        pointer,
        allocations: vec![Allocation {
            lot: key.lot_id,
            lot_revision: lot.map(|lot| lot.revision),
            unit: key.unit_id,
            qty,
            legs: vec![Leg {
                key,
                qty: delta,
                damage_from,
            }],
            loan: None,
        }],
    })
}

pub async fn ordinary_plan(
    db: &mut PgConnection,
    mut plan: Plan,
    input: &Value,
    submitted: &Value,
    command: &str,
) -> Result<Plan> {
    plan.donor = input.opt_uuid("donorId");
    if let Some(id) = plan.donor
        && !sqlx::query_scalar::<_, bool>(
            "SELECT EXISTS(SELECT 1 FROM donor WHERE id=$1 AND active)",
        )
        .bind(id)
        .fetch_one(&mut *db)
        .await?
    {
        return Err(Error::at("DEPENDENCY", "/donorId"));
    }
    if command == "POST /loans" {
        let member = input.uuid("memberId");
        if !sqlx::query_scalar::<_, bool>(
            "SELECT EXISTS(SELECT 1 FROM member WHERE id=$1 AND active)",
        )
        .bind(member)
        .fetch_one(&mut *db)
        .await?
        {
            return Err(Error::at("DEPENDENCY", "/memberId"));
        }
        plan.checkout = Some((member, input.opt_text("dueOn").and_then(wire::date)));
    }
    plan.note = input.opt_text("note").map(str::to_owned);
    plan.replacement = input
        .opt_text("replacesCorrectionId")
        .and_then(wire::event_id);
    if let Some(replaces) = plan.replacement {
        let valid: bool = sqlx::query_scalar(
            "SELECT EXISTS(SELECT 1 FROM event WHERE id=$1 AND kind IN ('reverse','correction'))",
        )
        .bind(replaces)
        .fetch_one(&mut *db)
        .await?;
        if !valid {
            return Err(Error::code("DEPENDENCY"));
        }
    }
    if !input["declared"].is_null() {
        let declared = &input["declared"];
        let amount = declared.number("amount");
        if amount < 0 {
            return Err(Error::invalid("/declared/amount"));
        }
        plan.declared = Some((amount, declared.text("currency").to_owned()));
    }
    plan.evidence = submitted.array("evidence").to_vec();
    if command == "POST /settlements" {
        plan.lines = settlement(db, &plan, input).await?;
    } else {
        let mut converted = Vec::new();
        for (index, line) in input.array("lines").iter().enumerate() {
            let pointer = format!("/lines/{index}");
            let item = Item::load(db, line.uuid("itemId")).await?;
            let entered = line.number("qty");
            let entry_unit = line.text("entryUnit");
            let (factor, entry_scale) =
                item.conversion(db, entry_unit)
                    .await
                    .map_err(|error| match error {
                        Error::Wire(_, _) => {
                            Error::at("UNREPRESENTABLE_QTY", format!("{pointer}/entryUnit"))
                        }
                        error => error,
                    })?;
            let base = (&entered * &factor).normalized();
            if entered <= 0
                || !wire::quantity(&entered, i64::from(entry_scale))
                || !wire::quantity(&base, i64::from(item.scale))
            {
                return Err(Error::at("UNREPRESENTABLE_QTY", format!("{pointer}/qty")));
            }
            converted.push((line, pointer, item, entered, entry_unit, factor, base));
        }
        for (_, pointer, item, ..) in &converted {
            if item.retired {
                return Err(Error::at("DEPENDENCY", format!("{pointer}/itemId")));
            }
        }

        let mut expired_issue = None;
        let mut loan_ids = BTreeSet::new();
        for (index, (line, pointer, item, entered, entry_unit, factor, base)) in
            converted.into_iter().enumerate()
        {
            let from = line.opt_uuid("from");
            let to = line.opt_uuid("to");

            let condition = line
                .opt_text("condition")
                .unwrap_or(if plan.kind == "repair" {
                    "damaged"
                } else {
                    "fit"
                });
            let outgoing = condition;
            let incoming = match plan.kind {
                "damage" => "damaged",
                "repair" => "fit",
                _ => condition,
            };
            let purpose = input.opt_text("purpose").unwrap_or(plan.kind);
            if purpose == "distribution" && condition != "fit" {
                return Err(Error::invalid(format!("{pointer}/condition")));
            }
            let expiry_confirmed = line["confirmExpired"] == true;
            let alloc_ids = line.array("loanAllocationIds");
            if plan.kind == "checkout" && alloc_ids.len() != line.array("allocations").len() {
                return Err(Error::at(
                    "ALLOCATION_MISMATCH",
                    format!("{pointer}/loanAllocationIds"),
                ));
            }
            let mut allocations = Vec::new();
            let mut traces = BTreeSet::new();
            for (a, allocation) in line.array("allocations").iter().enumerate() {
                let at = format!("{pointer}/allocations/{a}");
                let lot_id = allocation.opt_uuid("lotId");
                let unit = allocation.opt_uuid("unitId");
                let qty = allocation.number("qty");
                if qty <= 0
                    || !wire::quantity(&qty, i64::from(item.scale))
                    || !traces.insert((lot_id, unit))
                {
                    return Err(Error::at("ALLOCATION_MISMATCH", &at));
                }
                let lot = trace_revision(db, &item, lot_id, unit, &qty, &at).await?;
                if let Some(lot) = &lot {
                    let expiry = catalog::expiry(
                        lot.first,
                        lot.last,
                        plan.effective.with_timezone(&New_York).date_naive(),
                    );
                    if expiry == "expired" && plan.kind == "receipt" {
                        plan.expired.insert(lot.id);
                    }
                    if expiry == "expired"
                        && purpose == "distribution"
                        && !expiry_confirmed
                        && expired_issue.is_none()
                    {
                        expired_issue = Some(format!("{pointer}/confirmExpired"));
                    }
                }
                let key = |place, condition: &str| Key {
                    place_id: place,
                    item_id: item.id,
                    condition: condition.to_owned(),
                    lot_id,
                    unit_id: unit,
                };
                let mut legs = Vec::new();
                let damage_field = format!("{at}/damageFrom");
                let original_allocation = &submitted["lines"][index]["allocations"][a];
                let damage_from = Use::requested(allocation, original_allocation, &damage_field);
                let outgoing_qty = if from.is_some() { -&qty } else { Qty::from(0) };
                damage_shape(outgoing, &outgoing_qty, &damage_from, &damage_field)?;
                if let Some(place) = from {
                    legs.push(Leg {
                        key: key(place, outgoing),
                        qty: -&qty,
                        damage_from,
                    });
                }
                if let Some(place) = to {
                    legs.push(Leg::new(key(place, incoming), qty.clone()));
                }
                let loan = if plan.kind == "checkout" {
                    let id = wire::id(alloc_ids[a].as_str().unwrap()).unwrap();
                    if !loan_ids.insert(id) {
                        return Err(Error::at(
                            "IDENTITY_CONFLICT",
                            format!("{pointer}/loanAllocationIds/{a}"),
                        ));
                    }
                    Some(Obligation {
                        id,
                        qty: qty.clone(),
                        outcome: "checkout".to_owned(),
                        new_origin: from,
                    })
                } else {
                    None
                };
                allocations.push(Allocation {
                    lot: lot_id,
                    lot_revision: lot.map(|lot| lot.revision),
                    unit,
                    qty,
                    legs,
                    loan,
                });
            }
            let total: Qty = allocations.iter().map(|a| &a.qty).sum();
            if base != total {
                return Err(Error::at(
                    "ALLOCATION_MISMATCH",
                    format!("{pointer}/allocations"),
                ));
            }
            plan.lines.push(Line {
                item: item.id,
                entry_unit: entry_unit.to_owned(),
                entered,
                factor,
                base,
                purpose: purpose.to_owned(),
                expiry_confirmed,
                pointer,
                allocations,
            });
        }
        if let Some(pointer) = expired_issue {
            return Err(Error::at("EXPIRED_CONFIRMATION_REQUIRED", pointer));
        }
    }
    Ok(plan)
}

async fn settlement(db: &mut PgConnection, plan: &Plan, input: &Value) -> Result<Vec<Line>> {
    let mut totals = BTreeMap::<Uuid, Qty>::new();
    let mut checks = Vec::new();
    let mut lines = Vec::new();
    for (i, line) in input.array("lines").iter().enumerate() {
        let pointer = format!("/lines/{i}");
        let id = line.uuid("loanAllocationId");
        let loan = loan_trace(db, id).await?;
        let outcome = line.text("outcome");
        let qty = line.number("qty");
        let to = line.opt_uuid("to");
        let lot = line.opt_uuid("lotId");
        let unit = line.opt_uuid("unitId");
        if loan.member_id != line.uuid("memberId")
            || (lot, unit) != (loan.lot_id, loan.tracked_unit_id)
        {
            return Err(Error::at("DEPENDENCY", &pointer));
        }
        if (outcome == "lost") != to.is_none() || qty <= 0 {
            return Err(Error::at("ALLOCATION_MISMATCH", &pointer));
        }
        let item = Item::load(db, loan.item_id).await?;
        if !wire::quantity(&qty, i64::from(item.scale)) || unit.is_some() && qty != 1 {
            return Err(Error::at("UNREPRESENTABLE_QTY", format!("{pointer}/qty")));
        }
        let lot_revision = match lot {
            Some(lot) => Some(Lot::load(db, lot).await?.revision),
            None => None,
        };
        let mut legs = Vec::new();
        if let Some(place_id) = to {
            let condition = if outcome == "damaged" {
                "damaged"
            } else {
                "fit"
            }
            .to_owned();
            legs.push(Leg::new(
                Key {
                    place_id,
                    item_id: loan.item_id,
                    condition,
                    lot_id: lot,
                    unit_id: unit,
                },
                qty.clone(),
            ));
        }
        *totals.entry(id).or_default() += &qty;
        checks.push((
            pointer.clone(),
            loan.effective_at,
            totals[&id].clone(),
            loan.remaining,
        ));
        lines.push(Line {
            item: loan.item_id,
            entry_unit: item.base_unit,
            entered: qty.clone(),
            factor: Qty::from(1),
            base: qty.clone(),
            purpose: "settle".to_owned(),
            expiry_confirmed: false,
            pointer,
            allocations: vec![Allocation {
                lot,
                lot_revision,
                unit,
                legs,
                loan: Some(Obligation {
                    id,
                    qty: -&qty,
                    outcome: outcome.to_owned(),
                    new_origin: None,
                }),
                qty,
            }],
        });
    }
    for (pointer, checkout, total, remainder) in checks {
        if plan.effective < checkout {
            return Err(Error::at("LOAN_CHRONOLOGY", pointer));
        }
        if total > remainder {
            return Err(Error::at("LOAN_REMAINDER", pointer));
        }
    }
    Ok(lines)
}
