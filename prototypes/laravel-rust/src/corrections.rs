use std::collections::{BTreeMap, BTreeSet};

use serde_json::Value;
use sqlx::{FromRow, PgConnection};
use uuid::Uuid;

use crate::{
    db::{self, Acl},
    error::{Error, Result},
    ledger::{self, Allocation, Key, Leg, Line, Obligation, Plan, Recovery, Use},
    wire::{self, Input, Instant, Qty},
};

async fn correction_identity(
    db: &mut PgConnection,
    original: i64,
    mode: &str,
) -> Result<(Instant, String)> {
    let row: (Instant, String) = sqlx::query_as("SELECT effective_at,kind FROM event WHERE id=$1")
        .bind(original)
        .fetch_optional(&mut *db)
        .await?
        .ok_or_else(|| Error::code("NOT_FOUND"))?;
    if row.1 == "opening" && mode != "provenance" || row.1 == "reverse" && mode == "reverse" {
        return Err(Error::code("DEPENDENCY"));
    }
    if mode != "provenance" && sqlx::query_scalar::<_,bool>(
        "SELECT EXISTS(SELECT 1 FROM event WHERE original_id=$1 AND kind IN ('reverse','correction'))")
        .bind(original).fetch_one(db).await? {
        return Err(Error::code("ALREADY_COMPENSATED"));
    }
    Ok(row)
}

pub async fn correction_plan(
    db: &mut PgConnection,
    acl: &Acl,
    mut plan: Plan,
    input: &Value,
    submitted: &Value,
    pinned: Option<(Instant, bool)>,
) -> Result<Plan> {
    let original = plan.original.expect("correction target");
    let mode = input.text("mode");
    let (old_time, old_kind) = correction_identity(db, original, mode).await?;
    plan.places = db::event_scope_places(db, &[original]).await?;
    if plan.places.is_empty() {
        return Err(Error::code("NOT_FOUND"));
    }
    acl.require("correct", &plan.places)?;
    let is_count = old_kind == "count";
    match (mode, is_count) {
        (_, true) => acl.require("count", &plan.places)?,
        ("reverse", false) => {
            let capability = match old_kind.as_str() {
                "issue" => sqlx::query_scalar::<_,String>("SELECT CASE purpose WHEN 'dispose' THEN 'dispose' WHEN 'loss' THEN 'adjust'
                        ELSE 'issue' END FROM event_line WHERE event_id=$1 ORDER BY line_no LIMIT 1")
                    .bind(original).fetch_one(&mut *db).await?,
                "checkout" => "lend".to_owned(),
                "settle" => "settle".to_owned(),
                "custody_recovery" => "recover_custody".to_owned(),
                "correction" => "adjust".to_owned(),
                _ => old_kind,
            };
            acl.require(&capability, &plan.places)?;
            let stock: bool =
                sqlx::query_scalar("SELECT EXISTS(SELECT 1 FROM stock_delta WHERE event_id=$1)")
                    .bind(original)
                    .fetch_one(&mut *db)
                    .await?;
            if stock {
                acl.require("adjust", &plan.places)?;
            }
        }
        ("adjust", false) => acl.require("adjust", &plan.places)?,
        _ => (),
    }
    if mode == "provenance" {
        acl.provenance_eligible(&plan.places)?;
    } else {
        acl.eligible(&plan.places, "live")?;
    }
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
    plan.effective = at;
    if explicit {
        acl.require("backdate", &plan.places)?;
    }
    db::check_boundary(
        db,
        &plan.places,
        plan.effective,
        (mode == "reverse" && !is_count).then_some((old_time, original)),
    )
    .await?;
    if is_count || (mode == "reverse" && plan.effective < old_time) {
        return Err(Error::code("DEPENDENCY"));
    }
    plan.note = input.opt_text("note").map(str::to_owned);
    plan.reason = Some(input.text("reason").to_owned());
    let rows = input.array("adjustments");
    match mode {
        "reverse" if rows.is_empty() => plan.lines = inverse(db, original).await?,
        "provenance" if rows.is_empty() => (),
        "adjust" if !rows.is_empty() => {
            let submitted_indices = Key::submitted_indices(submitted, "adjustments");
            for row in rows {
                let key = Key::from_input(&row["key"]);
                let index = submitted_indices[&key];
                let delta = row.number("delta");
                if !plan.places.contains(&key.place_id) || delta == 0 {
                    return Err(Error::invalid(format!("/adjustments/{index}")));
                }
                plan.lines.push(
                    ledger::base_line(
                        db,
                        key,
                        delta,
                        Use::requested(
                            row,
                            &submitted["adjustments"][index],
                            &format!("/adjustments/{index}/damageFrom"),
                        ),
                        "correction",
                        format!("/adjustments/{index}"),
                    )
                    .await?,
                );
            }
        }
        _ => return Err(Error::invalid("/adjustments")),
    }
    Ok(plan)
}

#[derive(FromRow)]
struct OldLine {
    line_no: i32,
    item_id: Uuid,
    entry_unit: String,
    entered_qty: Qty,
    factor: Qty,
    base_qty: Qty,
    purpose: String,
    expiry_confirmed: bool,
}

#[derive(FromRow)]
struct OldAllocation {
    line_no: i32,
    allocation_no: i32,
    lot_id: Option<Uuid>,
    lot_revision: Option<i64>,
    tracked_unit_id: Option<Uuid>,
    qty: Qty,
}

#[derive(FromRow)]
struct OldLeg {
    id: i64,
    line_no: i32,
    allocation_no: i32,
    qty: Qty,
    #[sqlx(flatten)]
    key: Key,
}

async fn inverse(db: &mut PgConnection, original: i64) -> Result<Vec<Line>> {
    let old_lines: Vec<OldLine> = sqlx::query_as("SELECT line_no,item_id,entry_unit,entered_qty::numeric,factor::numeric,
        base_qty::numeric,purpose,expiry_confirmed FROM event_line WHERE event_id=$1 ORDER BY line_no")
        .bind(original).fetch_all(&mut *db).await?;
    let old_allocations: Vec<OldAllocation> = sqlx::query_as(
        "SELECT line_no,allocation_no,lot_id,lot_revision,tracked_unit_id,qty::numeric
        FROM allocation WHERE event_id=$1 ORDER BY line_no,allocation_no",
    )
    .bind(original)
    .fetch_all(&mut *db)
    .await?;
    let legs: Vec<OldLeg> = sqlx::query_as("SELECT sd.id,sd.line_no,sd.allocation_no,sd.qty::numeric,
        h.place_id,h.item_id,h.condition,h.lot_id,h.tracked_unit_id
        FROM stock_delta sd JOIN holding h ON h.id=sd.holding_id WHERE sd.event_id=$1 ORDER BY sd.id")
        .bind(original).fetch_all(&mut *db).await?;
    let mut effects = BTreeMap::<(i32, i32), Vec<Leg>>::new();
    for leg in legs {
        let damage_from = if leg.key.condition != "damaged" {
            vec![]
        } else if leg.qty > 0 {
            vec![Use {
                arrival: leg.id,
                qty: leg.qty.clone(),
                reverses: None,
                pointer: String::new(),
            }]
        } else {
            let portions: Vec<(i64,Qty)> = sqlx::query_as("SELECT arrival_id,qty::numeric FROM damage_use WHERE effect_id=$1 ORDER BY arrival_id")
                .bind(leg.id).fetch_all(&mut *db).await?;
            portions
                .into_iter()
                .map(|(arrival, qty)| Use {
                    arrival,
                    qty: -qty,
                    reverses: Some(leg.id),
                    pointer: String::new(),
                })
                .collect()
        };
        effects
            .entry((leg.line_no, leg.allocation_no))
            .or_default()
            .push(Leg {
                key: leg.key,
                qty: -leg.qty,
                damage_from,
            });
    }
    let mut obligations = BTreeMap::new();
    let old_loans: Vec<(i32,i32,Uuid,Qty,Qty,Qty)> = sqlx::query_as("SELECT d.line_no,d.allocation_no,d.loan_allocation_id,
        d.qty::numeric,la.remaining::numeric,la.lent::numeric FROM loan_delta d JOIN loan_allocation la ON la.id=d.loan_allocation_id
        WHERE d.event_id=$1").bind(original).fetch_all(&mut *db).await?;
    for (line, allocation, id, qty, remaining, lent) in old_loans {
        if &remaining - &qty < 0 || &remaining - &qty > lent {
            return Err(Error::code("DEPENDENCY"));
        }
        obligations.insert(
            (line, allocation),
            Obligation {
                id,
                qty: -qty,
                outcome: "reverse".to_owned(),
                new_origin: None,
            },
        );
    }
    let mut allocations = BTreeMap::<i32, Vec<Allocation>>::new();
    for row in old_allocations {
        let id = (row.line_no, row.allocation_no);
        allocations
            .entry(row.line_no)
            .or_default()
            .push(Allocation {
                lot: row.lot_id,
                lot_revision: row.lot_revision,
                unit: row.tracked_unit_id,
                qty: row.qty,
                legs: effects.remove(&id).unwrap_or_default(),
                loan: obligations.remove(&id),
            });
    }
    Ok(old_lines
        .into_iter()
        .map(|line| Line {
            item: line.item_id,
            entry_unit: line.entry_unit,
            entered: line.entered_qty,
            factor: line.factor,
            base: line.base_qty,
            purpose: line.purpose,
            expiry_confirmed: line.expiry_confirmed,
            pointer: format!("/lines/{}", line.line_no - 1),
            allocations: allocations.remove(&line.line_no).unwrap_or_default(),
        })
        .collect())
}

pub async fn recovery(
    db: &mut PgConnection,
    acl: &Acl,
    mut plan: Plan,
    input: &Value,
) -> Result<Value> {
    acl.require("recover_custody", &plan.places)?;
    acl.eligible(&plan.places, "live")?;
    let (at, explicit) = db::effective(
        plan.recorded,
        input.opt_text("effectiveAt").and_then(wire::instant),
    )?;
    plan.effective = at;
    if explicit {
        acl.require("backdate", &plan.places)?;
    }
    db::check_boundary(db, &plan.places, at, None).await?;
    let fail = || Error::code("DEPENDENCY");
    let unit = input.uuid("unitId");
    let source = input.event("sourceEventId");
    let loan = input.opt_uuid("loanAllocationId");
    let to = input.uuid("to");
    let state = input.text("fromState");
    let latest: Option<(i64,Instant,String,Option<i64>,Uuid)> = sqlx::query_as("SELECT e.id,e.effective_at,e.kind,e.original_id,a.item_id
        FROM allocation a JOIN event e ON e.id=a.event_id WHERE a.tracked_unit_id=$1 ORDER BY e.effective_at DESC,e.id DESC LIMIT 1")
        .bind(unit).fetch_optional(&mut *db).await?;
    let (latest_id, latest_time, kind, original, item) = latest.ok_or_else(fail)?;
    if latest_id != source
        || sqlx::query_scalar::<_, bool>(
            "SELECT EXISTS(SELECT 1 FROM holding WHERE tracked_unit_id=$1 AND qty>0)
        OR EXISTS(SELECT 1 FROM custody_recovery WHERE tracked_unit_id=$1 AND source_event_id=$2)",
        )
        .bind(unit)
        .bind(source)
        .fetch_one(&mut *db)
        .await?
    {
        return Err(fail());
    }

    let origin = if kind == "reverse" {
        let previous: Option<(Uuid, Option<Uuid>, String)> = sqlx::query_as(
            "SELECT origin_id,loan_allocation_id,from_state FROM custody_recovery
            WHERE event_id=$1 AND tracked_unit_id=$2",
        )
        .bind(original)
        .bind(unit)
        .fetch_optional(&mut *db)
        .await?;
        let (origin, old_loan, old_state) = previous.ok_or_else(fail)?;
        if old_loan != loan || old_state != state {
            return Err(fail());
        }
        origin
    } else if let Some(loan) = loan {
        let allocation = ledger::loan_trace(db, loan)
            .await
            .map_err(|err| match err {
                Error::Wire("NOT_FOUND", _) => fail(),
                _ => err,
            })?;
        if allocation.tracked_unit_id != Some(unit) || allocation.item_id != item {
            return Err(fail());
        }
        if state == "on_loan" {
            if allocation.checkout_id != source || kind != "checkout" || allocation.remaining != 1 {
                return Err(fail());
            }
        } else if allocation.remaining != 0
            || !sqlx::query_scalar::<_, bool>(
                "SELECT EXISTS(SELECT 1 FROM loan_delta
            WHERE event_id=$1 AND loan_allocation_id=$2 AND outcome='lost')",
            )
            .bind(source)
            .bind(loan)
            .fetch_one(&mut *db)
            .await?
        {
            return Err(fail());
        }
        allocation.source_place_id
    } else {
        if state != "lost" || kind != "issue" {
            return Err(fail());
        }
        sqlx::query_scalar("SELECT h.place_id FROM stock_delta sd JOIN holding h ON h.id=sd.holding_id
            JOIN event_line l USING(event_id,line_no) WHERE sd.event_id=$1 AND h.tracked_unit_id=$2 AND l.purpose='loss' AND sd.qty<0")
            .bind(source).bind(unit).fetch_optional(&mut *db).await?.ok_or_else(fail)?
    };

    let open: Vec<(Uuid,Qty)> = sqlx::query_as("SELECT la.id,la.remaining::numeric FROM loan_allocation la
        JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no)=(la.checkout_id,la.line_no,la.allocation_no)
        WHERE a.tracked_unit_id=$1 AND la.remaining>0").bind(unit).fetch_all(&mut *db).await?;
    if (state == "on_loan" && (open.len() != 1 || Some(open[0].0) != loan || open[0].1 != 1))
        || (state == "lost" && !open.is_empty())
    {
        return Err(fail());
    }

    if plan.places != BTreeSet::from([origin, to]) {
        return Err(fail());
    }
    if plan.effective < latest_time {
        return Err(fail());
    }
    plan.original = Some(source);
    plan.note = input.opt_text("note").map(str::to_owned);
    plan.reason = Some(input.text("reason").to_owned());
    plan.recovery = Some(Recovery {
        unit,
        loan,
        origin,
        to,
        state: state.to_owned(),
    });
    let key = Key {
        place_id: to,
        item_id: item,
        condition: input.text("condition").to_owned(),
        lot_id: None,
        unit_id: Some(unit),
    };
    let mut line = ledger::base_line(
        db,
        key,
        Qty::from(1),
        vec![],
        "custody_recovery",
        String::new(),
    )
    .await?;
    if state == "on_loan" {
        line.allocations[0].loan = Some(Obligation {
            id: loan.unwrap(),
            qty: Qty::from(-1),
            outcome: "recovered_by_staff".to_owned(),
            new_origin: None,
        });
    }
    plan.lines.push(line);
    plan.post(db, acl).await
}
