use std::collections::BTreeSet;

use serde_json::{Value, json};
use sqlx::{FromRow, PgConnection};
use uuid::Uuid;

use crate::{
    db::{self, Acl, Mode},
    error::{Error, Result},
    wire::{self, Date, Input, Qty},
};

#[derive(Clone, Debug, FromRow)]
pub struct Item {
    pub id: Uuid,
    name: String,
    description: String,
    category: Option<String>,
    variant: Option<String>,
    pub base_unit: String,
    pub tracking: String,
    is_set: bool,
    composition_note: Option<String>,
    pub retired: bool,
    revision: i64,
    pub scale: i16,
}

impl Item {
    pub async fn load(db: &mut PgConnection, id: Uuid) -> Result<Self> {
        sqlx::query_as("SELECT i.*,u.quantity_scale AS scale FROM item i JOIN unit u ON u.code=i.base_unit WHERE i.id=$1")
            .bind(id).fetch_optional(db).await?.ok_or_else(|| Error::code("NOT_FOUND"))
    }

    pub async fn conversion(&self, db: &mut PgConnection, entry: &str) -> Result<(Qty, i16)> {
        if entry == self.base_unit {
            return Ok((Qty::from(1), self.scale));
        }
        sqlx::query_as(
            "SELECT c.factor::numeric,u.quantity_scale FROM conversion c
            JOIN unit u ON u.code=c.entry_unit WHERE c.item_id=$1 AND c.entry_unit=$2",
        )
        .bind(self.id)
        .bind(entry)
        .fetch_optional(db)
        .await?
        .ok_or_else(|| Error::code("UNREPRESENTABLE_QTY"))
    }

    pub async fn response(&self, db: &mut PgConnection) -> Result<Value> {
        let codes: Vec<(String, bool)> = sqlx::query_as(
            "SELECT code,canonical FROM item_code WHERE item_id=$1 ORDER BY code COLLATE \"C\"",
        )
        .bind(self.id)
        .fetch_all(&mut *db)
        .await?;
        let conversions: Vec<(String, Qty)> = sqlx::query_as(
            "SELECT entry_unit,factor::numeric FROM conversion WHERE item_id=$1 ORDER BY entry_unit COLLATE \"C\"")
            .bind(self.id).fetch_all(db).await?;
        Ok(json!({
            "id":self.id,"code":codes.iter().find(|(_, canonical)| *canonical).map(|(code, _)| code),
            "aliases":codes.iter().filter(|(_, canonical)| !canonical).map(|(code, _)| code).collect::<Vec<_>>(),
            "name":self.name,"description":self.description,"category":self.category,"variant":self.variant,
            "baseUnit":self.base_unit,"tracking":self.tracking,"isSet":self.is_set,"compositionNote":self.composition_note,
            "conversions":conversions.into_iter().map(|(unit,factor)| json!({"entryUnit":unit,"factor":wire::decimal(&factor)})).collect::<Vec<_>>(),
            "retired":self.retired,"version":self.revision
        }))
    }
}

pub async fn visible_item(db: &mut PgConnection, acl: &Acl, item: Uuid) -> Result<Item> {
    if acl.mode("catalog_read", None) != Mode::Direct {
        let visible: bool = sqlx::query_scalar(
            "SELECT EXISTS(
            SELECT 1 FROM holding WHERE item_id=$1 AND place_id=ANY($2) AND qty>0
            UNION ALL SELECT 1 FROM loan_allocation la JOIN allocation a ON
                (a.event_id,a.line_no,a.allocation_no)=(la.checkout_id,la.line_no,la.allocation_no)
                WHERE a.item_id=$1 AND la.source_place_id=ANY($2) AND la.remaining>0)",
        )
        .bind(item)
        .bind(Vec::from_iter(acl.visible_leaves(None)))
        .fetch_one(&mut *db)
        .await?;
        if !visible {
            return Err(Error::code("NOT_FOUND"));
        }
    }
    Item::load(db, item).await
}

pub async fn write_item(
    db: &mut PgConnection,
    acl: &Acl,
    id: Uuid,
    input: &Value,
    edit: bool,
) -> Result<Value> {
    let current = if edit {
        Some(visible_item(db, acl, id).await?)
    } else {
        None
    };
    if current.as_ref().is_some_and(|item| {
        item.revision != input.integer("expectedVersion") || item.revision >= i64::from(i32::MAX)
    }) {
        return Err(Error::code("STALE_VERSION"));
    }
    acl.require("catalog_write", &BTreeSet::new())?;
    if let Some(item) = &current {
        let incompatible =
            item.base_unit != input.text("baseUnit") || item.tracking != input.text("tracking");
        if incompatible
            && sqlx::query_scalar::<_, bool>(
                "SELECT EXISTS(SELECT 1 FROM event_line WHERE item_id=$1)
",
            )
            .bind(id)
            .fetch_one(&mut *db)
            .await?
        {
            return Err(Error::code("REFERENCE_IN_USE"));
        }
        if input["retired"] == true
            && sqlx::query_scalar::<_, bool>(
                "SELECT EXISTS(SELECT 1 FROM holding WHERE item_id=$1 AND qty>0)
            OR EXISTS(SELECT 1 FROM loan_allocation l JOIN allocation a
                ON (a.event_id,a.line_no,a.allocation_no)=(l.checkout_id,l.line_no,l.allocation_no)
                WHERE a.item_id=$1 AND l.remaining>0)",
            )
            .bind(id)
            .fetch_one(&mut *db)
            .await?
        {
            return Err(Error::code("REFERENCE_IN_USE"));
        }
    }

    let base = input.text("baseUnit");
    let code = input.text("code");
    let codes: BTreeSet<_> = std::iter::once(code)
        .chain(
            input
                .array("aliases")
                .iter()
                .map(|alias| alias.as_str().unwrap()),
        )
        .collect();
    let units: BTreeSet<_> = std::iter::once(base)
        .chain(
            input
                .array("conversions")
                .iter()
                .map(|c| c.text("entryUnit")),
        )
        .collect();
    let found: i64 = sqlx::query_scalar("SELECT count(*) FROM unit WHERE code=ANY($1)")
        .bind(Vec::from_iter(units.iter().copied()))
        .fetch_one(&mut *db)
        .await?;
    if found != units.len() as i64 {
        return Err(Error::code("NOT_FOUND"));
    }

    let sql = if edit {
        "UPDATE item SET name=$2,description=$3,category=$4,variant=$5,base_unit=$6,tracking=$7,
            is_set=$8,composition_note=$9,retired=$10,revision=revision+1 WHERE id=$1"
    } else {
        "INSERT INTO item (id,name,description,category,variant,base_unit,tracking,is_set,composition_note,retired)
            VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10)"
    };
    sqlx::query(sql)
        .bind(id)
        .bind(input.text("name"))
        .bind(input.text("description"))
        .bind(input.opt_text("category"))
        .bind(input.opt_text("variant"))
        .bind(base)
        .bind(input.text("tracking"))
        .bind(input["isSet"].as_bool().unwrap())
        .bind(input.opt_text("compositionNote"))
        .bind(input["retired"].as_bool().unwrap_or(false))
        .execute(&mut *db)
        .await?;
    sqlx::query("UPDATE item_code SET canonical=false WHERE item_id=$1 AND canonical")
        .bind(id)
        .execute(&mut *db)
        .await?;
    for alias in codes {
        let result = sqlx::query("INSERT INTO item_code (code,item_id,canonical) VALUES ($1,$2,$3)
            ON CONFLICT (code) DO UPDATE SET canonical=excluded.canonical WHERE item_code.item_id=excluded.item_id")
            .bind(alias).bind(id).bind(alias == code).execute(&mut *db).await?;
        if result.rows_affected() == 0 {
            return Err(Error::code("IDENTITY_CONFLICT"));
        }
    }
    sqlx::query("DELETE FROM conversion WHERE item_id=$1")
        .bind(id)
        .execute(&mut *db)
        .await?;
    for conversion in input.array("conversions") {
        sqlx::query("INSERT INTO conversion (item_id,entry_unit,factor) VALUES ($1,$2,$3)")
            .bind(id)
            .bind(conversion.text("entryUnit"))
            .bind(conversion.number("factor"))
            .execute(&mut *db)
            .await?;
    }
    Item::load(db, id).await?.response(db).await
}

#[derive(Clone, Debug, FromRow)]
pub struct Lot {
    pub id: Uuid,
    pub item_id: Uuid,
    pub code: String,
    pub revision: i64,
    pub first: Option<Date>,
    pub last: Option<Date>,
    manufactured_on: Option<Date>,
    precision: String,
    source_note: Option<String>,
}

impl Lot {
    pub async fn load(db: &mut PgConnection, id: Uuid) -> Result<Self> {
        sqlx::query_as("SELECT l.*, r.revision, r.expiry_first AS first, r.expiry_last AS last,
                r.manufactured_on, r.precision, r.source_note
            FROM lot l JOIN lot_revision r ON r.lot_id=l.id WHERE l.id=$1 ORDER BY r.revision DESC LIMIT 1")
            .bind(id).fetch_optional(db).await?.ok_or_else(|| Error::code("NOT_FOUND"))
    }

    pub fn response(&self) -> Value {
        json!({"id":self.id,"itemId":self.item_id,"code":self.code,"version":self.revision,
            "manufacturedOn":self.manufactured_on.map(|d|d.to_string()),"precision":self.precision,"first":self.first.map(|d|d.to_string()),"last":self.last.map(|d|d.to_string()),"sourceNote":self.source_note})
    }
}

pub fn expiry(first: Option<Date>, last: Option<Date>, day: Date) -> &'static str {
    match first.zip(last) {
        Some((_, last)) if day > last => "expired",
        Some((first, last)) if first < day && first != last => "uncertain",
        Some(_) => "valid",
        None => "unknown",
    }
}

pub async fn write_lot(
    db: &mut PgConnection,
    acl: &Acl,
    id: Uuid,
    input: &Value,
    edit: bool,
) -> Result<Value> {
    let (item_id, revision) = if edit {
        let current = Lot::load(db, id).await?;
        visible_item(db, acl, current.item_id).await?;
        if current.revision != input.integer("expectedVersion")
            || current.revision >= i64::from(i32::MAX)
        {
            return Err(Error::code("STALE_VERSION"));
        }
        (current.item_id, current.revision + 1)
    } else {
        (input.uuid("itemId"), 1)
    };
    let item = visible_item(db, acl, item_id).await?;
    acl.require("catalog_write", &BTreeSet::new())?;
    if item.tracking != "lot" || item.retired {
        return Err(Error::invalid("/itemId"));
    }
    let first = input.opt_text("first").and_then(wire::date);
    let last = input.opt_text("last").and_then(wire::date);
    let manufactured = input.opt_text("manufacturedOn").and_then(wire::date);
    let precision = input.text("precision");
    let valid = match (precision, first, last) {
        ("unknown", None, None) => true,
        ("day", Some(first), Some(last)) => first == last,
        ("month", Some(first), Some(last)) => {
            use chrono::Datelike;
            first.day() == 1
                && first.year() == last.year()
                && first.month() == last.month()
                && last.succ_opt().is_some_and(|date| date.day() == 1)
        }
        ("range", Some(first), Some(last)) => first <= last,
        _ => false,
    };
    if !valid
        || manufactured
            .zip(last)
            .is_some_and(|(first, last)| first > last)
    {
        return Err(Error::invalid("/first"));
    }
    if !edit {
        sqlx::query("INSERT INTO lot (id,item_id,code) VALUES ($1,$2,$3)")
            .bind(id)
            .bind(item_id)
            .bind(input.text("code"))
            .execute(&mut *db)
            .await?;
    }
    sqlx::query("INSERT INTO lot_revision (lot_id,revision,manufactured_on,expiry_first,expiry_last,source_note,precision)
            VALUES ($1,$2,$3,$4,$5,$6,$7)")
        .bind(id).bind(revision).bind(manufactured).bind(first).bind(last)
        .bind(input.opt_text("sourceNote")).bind(precision).execute(&mut *db).await?;
    Ok(Lot::load(db, id).await?.response())
}

pub async fn write_unit(db: &mut PgConnection, acl: &Acl, input: &Value) -> Result<Value> {
    let item = visible_item(db, acl, input.uuid("itemId")).await?;
    acl.require("catalog_write", &BTreeSet::new())?;
    if item.tracking != "serial" || item.retired {
        return Err(Error::invalid("/itemId"));
    }
    sqlx::query(
        "INSERT INTO tracked_unit (id,item_id,asset_tag,manufacturer_serial) VALUES ($1,$2,$3,$4)",
    )
    .bind(input.uuid("id"))
    .bind(input.uuid("itemId"))
    .bind(input.text("assetTag"))
    .bind(input.opt_text("manufacturerSerial"))
    .execute(db)
    .await?;
    Ok(input.clone())
}

pub async fn unit_visible(db: &mut PgConnection, acl: &Acl, id: Uuid) -> Result<bool> {
    let custody: Option<Uuid> = sqlx::query_scalar(
        "SELECT coalesce(cr.origin_id, h.place_id, la.source_place_id) FROM serial_presence s
         LEFT JOIN holding h ON h.id = s.holding_id
         LEFT JOIN loan_allocation la ON la.id = s.loan_allocation_id
         LEFT JOIN event inverse ON inverse.id = s.to_event_id AND inverse.kind = 'reverse'
         LEFT JOIN custody_recovery cr ON cr.event_id = inverse.original_id
             AND cr.event_id = s.from_event_id AND cr.tracked_unit_id = s.tracked_unit_id
         WHERE s.tracked_unit_id = $1 AND (s.to_event_id IS NULL OR s.holding_id IS NOT NULL)
         ORDER BY (s.to_event_id IS NULL) DESC, lower(s.ord_span) DESC LIMIT 1",
    )
    .bind(id)
    .fetch_optional(db)
    .await?
    .flatten();
    Ok(
        custody.map_or(acl.mode("catalog_read", None) == Mode::Direct, |place| {
            acl.can_read(place)
        }),
    )
}

pub async fn scan(db: &mut PgConnection, acl: &Acl, code: &str) -> Result<Value> {
    let candidates: Vec<(String, Uuid, Uuid)> = sqlx::query_as("SELECT 'item',item_id,item_id FROM item_code WHERE code=$1
        UNION SELECT 'unit',id,item_id FROM tracked_unit WHERE asset_tag=$1 OR manufacturer_serial=$1")
        .bind(code).fetch_all(&mut *db).await?;
    let mut result = None;
    let catalog_visible = acl.mode("catalog_read", None) == Mode::Direct;
    for (kind, id, item) in candidates {
        let visible = if kind == "item" {
            catalog_visible
        } else {
            unit_visible(db, acl, id).await?
        };
        if visible {
            if result.is_some() {
                return Err(Error::code("IDENTITY_CONFLICT"));
            }
            result = Some(json!({"type":kind,"id":id,"itemId":item}));
        }
    }
    result.ok_or_else(|| Error::code("NOT_FOUND"))
}

pub async fn replace_grants(db: &mut PgConnection, acl: &Acl, input: &Value) -> Result<Value> {
    let id = input.uuid("accountId");
    let account: bool = sqlx::query_scalar("SELECT EXISTS(SELECT 1 FROM account WHERE id=$1)")
        .bind(id)
        .fetch_one(&mut *db)
        .await?;
    if !account {
        return Err(Error::code("NOT_FOUND"));
    }
    acl.require("manage_grants", &BTreeSet::new())?;
    sqlx::query("DELETE FROM capability WHERE account_id=$1")
        .bind(id)
        .execute(&mut *db)
        .await?;
    for grant in input.array("grants") {
        sqlx::query("INSERT INTO capability (account_id,name,place_id,mode) VALUES ($1,$2,$3,$4)")
            .bind(id)
            .bind(grant.text("name"))
            .bind(grant.opt_uuid("placeId"))
            .bind(grant.text("mode"))
            .execute(&mut *db)
            .await?;
    }
    sqlx::query("UPDATE account SET auth_rev=auth_rev+1 WHERE id=$1")
        .bind(id)
        .execute(db)
        .await?;
    Ok(input.clone())
}

pub async fn retire(
    db: &mut PgConnection,
    acl: &Acl,
    id: Uuid,
    revision: i64,
    actor: Uuid,
    now: wire::Instant,
) -> Result<Value> {
    let place = acl.visible_place(id)?;
    let leaves = acl.leaves(Some(id));
    if place.revision != revision || revision >= i64::from(i32::MAX) {
        return Err(Error::code("STALE_VERSION"));
    }
    acl.require(
        "retire_place",
        &leaves.iter().copied().chain([id]).collect(),
    )?;
    if place.retired {
        return Err(Error::code("PLACE_INELIGIBLE"));
    }
    let used: bool = sqlx::query_scalar(
        "SELECT EXISTS(SELECT 1 FROM holding WHERE place_id=ANY($1) AND qty>0)
        OR EXISTS(SELECT 1 FROM loan_allocation WHERE source_place_id=ANY($1) AND remaining>0)",
    )
    .bind(Vec::from_iter(leaves.iter().copied()))
    .fetch_one(&mut *db)
    .await?;
    if used {
        return Err(Error::code("REFERENCE_IN_USE"));
    }
    db::bump_places_except(
        db,
        acl,
        &leaves.iter().copied().chain([id]).collect(),
        Some(id),
    )
    .await?;
    sqlx::query("UPDATE place SET retired=true,revision=revision+1 WHERE id=$1")
        .bind(id)
        .execute(&mut *db)
        .await?;
    sqlx::query(
        "INSERT INTO audit (actor_id,at,object_type,object_key,action,evidence)
        VALUES ($1,$2,'place',$3,'retire',$4)",
    )
    .bind(actor)
    .bind(now)
    .bind(id.to_string())
    .bind(json!({"revision":revision+1}))
    .execute(db)
    .await?;
    Ok(json!({"id":id,"revision":revision+1,"retired":true}))
}
