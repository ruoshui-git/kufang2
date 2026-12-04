use std::collections::BTreeSet;

use serde_json::Value;
use sqlx::PgConnection;
use uuid::Uuid;

use crate::{
    catalog,
    db::{self, Acl, Scope},
    error::{Error, Result},
    wire::{self, Input},
};

#[derive(Clone, Debug, Default, Eq, PartialEq)]
pub struct Discovery {
    pub scope: Scope,
    pub business: BTreeSet<Uuid>,
    pub guards: BTreeSet<Uuid>,
    items: BTreeSet<Uuid>,
    units: BTreeSet<Uuid>,
    lots: BTreeSet<Uuid>,
    codes: BTreeSet<String>,
    measure_units: BTreeSet<String>,
    members: BTreeSet<Uuid>,
    donors: BTreeSet<Uuid>,
    originals: BTreeSet<i64>,
    loans: BTreeSet<Uuid>,
    damage: BTreeSet<i64>,
    explicit_inputs: BTreeSet<Uuid>,
}

impl Discovery {
    fn place(&mut self, id: Uuid) {
        self.business.insert(id);
        self.scope.place_ids.insert(id);
    }

    fn trace(&mut self, input: &Value) {
        self.scope.item_ids.extend(input.opt_uuid("itemId"));
        self.lots.extend(input.opt_uuid("lotId"));
        self.units.extend(input.opt_uuid("unitId"));
        self.damage.extend(
            input
                .array("damageFrom")
                .iter()
                .map(|row| row.event("deltaId")),
        );
    }

    pub async fn collect(
        db: &mut PgConnection,
        acl: &Acl,
        command: &str,
        input: &Value,
        target: &Value,
    ) -> Result<Self> {
        let mut d = Self::default();
        d.trace(input);
        d.members.extend(input.opt_uuid("memberId"));
        d.donors.extend(input.opt_uuid("donorId"));
        d.loans.extend(input.opt_uuid("loanAllocationId"));
        d.originals
            .extend(input.opt_text("sourceEventId").and_then(wire::event_id));
        d.originals.extend(
            input
                .opt_text("replacesCorrectionId")
                .and_then(wire::event_id),
        );
        d.scope.upload_ids.extend(
            input
                .array("evidence")
                .iter()
                .map(|row| row.uuid("uploadId")),
        );
        if let Some(to) = input.opt_uuid("to") {
            d.place(to);
        }
        for line in input.array("lines") {
            d.trace(line);
            d.members.extend(line.opt_uuid("memberId"));
            d.loans.extend(line.opt_uuid("loanAllocationId"));
            d.measure_units
                .extend(line.opt_text("entryUnit").map(str::to_owned));
            for id in [line.opt_uuid("from"), line.opt_uuid("to")]
                .into_iter()
                .flatten()
            {
                d.place(id);
            }
            for allocation in line.array("allocations") {
                d.trace(allocation);
            }
            // New checkout allocation identities may not exist yet.
            d.explicit_inputs.extend(
                line.array("loanAllocationIds")
                    .iter()
                    .filter_map(|id| wire::id(id.as_str()?)),
            );
        }
        for observation in input
            .array("observations")
            .iter()
            .chain(input.array("targets"))
            .chain(input.array("adjustments"))
        {
            d.trace(&observation["key"]);
            d.trace(observation);
            d.place(observation["key"].uuid("placeId"));
        }
        for id in input.array("placeIds") {
            d.place(wire::id(id.as_str().unwrap()).unwrap());
        }
        match command {
            "POST /events/{E}/corrections" => {
                d.originals.insert(target.event("E"));
            }
            "POST /counts/{id}/confirm" => {
                let count = target.uuid("id");
                let exists: bool =
                    sqlx::query_scalar("SELECT EXISTS(SELECT 1 FROM count_session WHERE id=$1)")
                        .bind(count)
                        .fetch_one(&mut *db)
                        .await?;
                if !exists {
                    return Err(Error::code("NOT_FOUND"));
                }
                for id in sqlx::query_scalar::<_, Uuid>(
                    "SELECT place_id FROM count_scope WHERE count_id=$1",
                )
                .bind(count)
                .fetch_all(&mut *db)
                .await?
                {
                    d.place(id);
                }
                for (item, lot, unit, damage) in sqlx::query_as::<_, (Uuid, Option<Uuid>, Option<Uuid>, Value)>(
                    "SELECT item_id,lot_id,tracked_unit_id,damage_from FROM count_row WHERE count_id=$1",
                )
                .bind(count)
                .fetch_all(&mut *db)
                .await?
                {
                    d.scope.item_ids.insert(item);
                    d.lots.extend(lot);
                    d.units.extend(unit);
                    for source in damage.as_array().into_iter().flatten() {
                        d.damage.insert(source.event("deltaId"));
                    }
                }
            }
            "POST /places/{id}/retire" | "POST /rooms/{id}/go-live" | "POST /openings/replace" => {
                let root = input
                    .opt_uuid("roomId")
                    .unwrap_or_else(|| target.uuid("id"));
                acl.visible_place(root)?;
                d.guards.insert(root);
                let leaves = acl.leaves(Some(root));
                for id in leaves {
                    if command == "POST /places/{id}/retire"
                        || !acl.ancestry(id).iter().any(|id| acl.places[id].retired)
                    {
                        d.place(id);
                    }
                }
                if command == "POST /openings/replace" {
                    for (item, lot, unit) in sqlx::query_as::<_, (Uuid, Option<Uuid>, Option<Uuid>)>(
                        "SELECT item_id,lot_id,tracked_unit_id FROM holding WHERE place_id=ANY($1) AND qty>0")
                        .bind(Vec::from_iter(d.business.iter().copied())).fetch_all(&mut *db).await? {
                        d.scope.item_ids.insert(item);
                        d.lots.extend(lot);
                        d.units.extend(unit);
                    }
                }
            }
            "POST /items" | "PUT /items/{id}" => {
                let id = input.opt_uuid("id").unwrap_or_else(|| target.uuid("id"));
                d.items.insert(id);
                if command.starts_with("PUT") {
                    d.scope.item_ids.insert(id);
                }
                d.scope.item_ids.extend(input.opt_uuid("itemId"));
                d.codes.insert(input.text("code").to_owned());
                d.codes.extend(
                    input
                        .array("aliases")
                        .iter()
                        .map(|alias| alias.as_str().unwrap().to_owned()),
                );
                d.measure_units.insert(input.text("baseUnit").to_owned());
                d.measure_units.extend(
                    input
                        .array("conversions")
                        .iter()
                        .map(|row| row.text("entryUnit").to_owned()),
                );
            }
            "POST /lots" => {
                d.lots.insert(input.uuid("id"));
            }
            "PUT /lots/{id}" => {
                d.lots.insert(target.uuid("id"));
            }
            "PUT /admin/grants" => {
                for place in input
                    .array("grants")
                    .iter()
                    .filter_map(|grant| grant.opt_uuid("placeId"))
                {
                    acl.visible_place(place)?;
                    d.scope.place_ids.extend(acl.leaves(Some(place)));
                }
            }
            "POST /units/tracked" => {
                d.units.insert(input.uuid("id"));
                d.codes.insert(input.text("assetTag").to_owned());
            }
            _ => (),
        }
        if command == "POST /counts" {
            // Existing effective keys take the same item and unit guards as
            // explicit observations. Rediscovery detects arrivals during locking.
            for (item, lot, unit) in sqlx::query_as::<_, (Uuid, Option<Uuid>, Option<Uuid>)>(
                "SELECT DISTINCT item_id,lot_id,tracked_unit_id FROM holding WHERE place_id=ANY($1)")
                .bind(Vec::from_iter(d.business.iter().copied())).fetch_all(&mut *db).await? {
                d.scope.item_ids.insert(item);
                d.lots.extend(lot);
                d.units.extend(unit);
            }
        }
        if !d.originals.is_empty() {
            let mut events = vec![];
            let replacement = input
                .opt_text("replacesCorrectionId")
                .and_then(wire::event_id);
            for event in &d.originals {
                let original: Option<i64> =
                    sqlx::query_scalar("SELECT original_id FROM event WHERE id=$1")
                        .bind(event)
                        .fetch_optional(&mut *db)
                        .await?
                        .ok_or_else(|| Error::code("NOT_FOUND"))?;
                events.push(*event);
                if replacement == Some(*event) {
                    events.extend(original);
                }
            }
            let places = db::event_scope_places(db, &events).await?;
            d.scope.place_ids.extend(places.iter().copied());
            if command == "POST /events/{E}/corrections" {
                d.guards.extend(places);
                d.business.extend(
                    sqlx::query_scalar::<_, Uuid>(
                        "SELECT place_id FROM event_place WHERE event_id=$1",
                    )
                    .bind(target.event("E"))
                    .fetch_all(&mut *db)
                    .await?,
                );
            }
            let rows: Vec<(Uuid, Option<Uuid>, Option<Uuid>)> = sqlx::query_as(
                "SELECT item_id, lot_id, tracked_unit_id FROM allocation WHERE event_id=ANY($1)",
            )
            .bind(&events)
            .fetch_all(&mut *db)
            .await?;
            for (item, lot, unit) in rows {
                d.scope.item_ids.insert(item);
                d.lots.extend(lot);
                d.units.extend(unit);
            }
            if command == "POST /events/{E}/corrections" {
                d.loans.extend(
                    sqlx::query_scalar::<_, Uuid>(
                        "SELECT DISTINCT loan_allocation_id FROM loan_delta WHERE event_id=ANY($1)",
                    )
                    .bind(&events)
                    .fetch_all(&mut *db)
                    .await?,
                );
            }
        }
        if command == "POST /custody-recoveries" {
            let origin: Option<Uuid> = sqlx::query_scalar(
                "SELECT cr.origin_id FROM event e JOIN custody_recovery cr ON cr.event_id=e.original_id
                 WHERE e.id=$1 AND e.kind='reverse' AND cr.tracked_unit_id=$2
                 UNION ALL
                 SELECT h.place_id FROM stock_delta d JOIN holding h ON h.id=d.holding_id
                 JOIN event_line l ON (d.event_id,d.line_no)=(l.event_id,l.line_no)
                 WHERE d.event_id=$1 AND h.tracked_unit_id=$2 AND l.purpose='loss' AND d.qty<0 LIMIT 1")
                .bind(input.event("sourceEventId")).bind(input.uuid("unitId")).fetch_optional(&mut *db).await?;
            if let Some(origin) = origin {
                d.place(origin);
            }
        }
        for loan in d.loans.clone() {
            let row: Option<(Uuid, Uuid, Option<Uuid>, Option<Uuid>)> = sqlx::query_as(
                "SELECT l.source_place_id,a.item_id,a.lot_id,a.tracked_unit_id FROM loan_allocation l JOIN allocation a
                    ON (a.event_id,a.line_no,a.allocation_no)=(l.checkout_id,l.line_no,l.allocation_no) WHERE l.id=$1")
                .bind(loan).fetch_optional(&mut *db).await?;
            let Some((place, item, lot, unit)) = row else {
                return Err(Error::code("NOT_FOUND"));
            };
            d.place(place);
            d.scope.item_ids.insert(item);
            d.lots.extend(lot);
            d.units.extend(unit);
        }
        for delta in &d.damage {
            let (place, item) = sqlx::query_as::<_, (Uuid, Uuid)>(
                "SELECT h.place_id,h.item_id FROM stock_delta sd
                JOIN holding h ON h.id=sd.holding_id WHERE sd.id=$1",
            )
            .bind(delta)
            .fetch_optional(&mut *db)
            .await?
            .ok_or_else(|| Error::code("NOT_FOUND"))?;
            d.scope.place_ids.insert(place);
            d.scope.item_ids.insert(item);
        }
        let new_lot = (command == "POST /lots").then(|| input.uuid("id"));
        for lot in &d.lots {
            if Some(*lot) == new_lot {
                continue;
            }
            let item = sqlx::query_scalar::<_, Uuid>("SELECT item_id FROM lot WHERE id=$1")
                .bind(lot)
                .fetch_optional(&mut *db)
                .await?
                .ok_or_else(|| Error::code("NOT_FOUND"))?;
            d.scope.item_ids.insert(item);
        }
        let new_unit = (command == "POST /units/tracked").then(|| input.uuid("id"));
        for unit in &d.units {
            if Some(*unit) == new_unit {
                continue;
            }
            let owner =
                sqlx::query_scalar::<_, Uuid>("SELECT item_id FROM tracked_unit WHERE id=$1")
                    .bind(unit)
                    .fetch_optional(&mut *db)
                    .await?;
            let owner = owner.ok_or_else(|| Error::code("NOT_FOUND"))?;
            if command == "POST /custody-recoveries" && input.opt_uuid("unitId") == Some(*unit) {
                if !catalog::unit_visible(db, acl, *unit).await? {
                    return Err(Error::code("NOT_FOUND"));
                }
                d.items.insert(owner);
            } else {
                d.scope.item_ids.insert(owner);
            }
        }
        let members: i64 = sqlx::query_scalar("SELECT count(*) FROM member WHERE id=ANY($1)")
            .bind(Vec::from_iter(d.members.iter().copied()))
            .fetch_one(&mut *db)
            .await?;
        let donors: i64 = sqlx::query_scalar("SELECT count(*) FROM donor WHERE id=ANY($1)")
            .bind(Vec::from_iter(d.donors.iter().copied()))
            .fetch_one(&mut *db)
            .await?;
        if members != d.members.len() as i64 || donors != d.donors.len() as i64 {
            return Err(Error::code("NOT_FOUND"));
        }
        d.guards.extend(d.business.iter().copied());
        d.items.extend(d.scope.item_ids.iter().copied());
        Ok(d)
    }

    pub async fn lock(&self, db: &mut PgConnection, acl: &Acl, command: &str) -> Result<()> {
        acl.guard_places(db, &self.guards).await?;
        for unit in &self.measure_units {
            db::advisory(db, "unit", unit, false).await?;
        }
        let edit = matches!(command, "POST /items" | "PUT /items/{id}");
        for item in &self.items {
            db::advisory(db, "item", &item.to_string(), edit).await?;
        }
        for code in &self.codes {
            db::advisory(db, "item-code", code, true).await?;
        }
        let edit_lot = matches!(command, "POST /lots" | "PUT /lots/{id}");
        for lot in &self.lots {
            db::advisory(db, "lot", &lot.to_string(), edit_lot).await?;
        }
        for unit in &self.units {
            db::advisory(db, "tracked-unit", &unit.to_string(), true).await?;
        }
        for member in &self.members {
            db::advisory(db, "member", &member.to_string(), false).await?;
        }
        for donor in &self.donors {
            db::advisory(db, "donor", &donor.to_string(), false).await?;
        }
        for event in &self.originals {
            db::advisory(db, "event", &event.to_string(), true).await?;
        }
        for loan in self.loans.union(&self.explicit_inputs) {
            db::advisory(db, "loan", &loan.to_string(), true).await?;
            sqlx::query("SELECT id FROM loan_allocation WHERE id=$1 FOR UPDATE")
                .bind(loan)
                .execute(&mut *db)
                .await?;
        }
        if !self.business.is_empty() && !self.items.is_empty() {
            sqlx::query("SELECT id FROM holding WHERE place_id=ANY($1) AND item_id=ANY($2)
                ORDER BY place_id,item_id,condition COLLATE \"C\",lot_id NULLS FIRST,tracked_unit_id NULLS FIRST,id FOR UPDATE")
                .bind(Vec::from_iter(self.business.iter().copied())).bind(Vec::from_iter(self.items.iter().copied()))
                .execute(&mut *db).await?;
        }
        for upload in &self.scope.upload_ids {
            db::advisory(db, "upload", &upload.to_string(), false).await?;
        }
        Ok(())
    }
}
