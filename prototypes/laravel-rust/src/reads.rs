use std::collections::BTreeMap;

use base64::{Engine as _, engine::general_purpose::URL_SAFE_NO_PAD};
use chrono_tz::America::New_York;
use hmac::{Hmac, Mac};
use serde_json::{Value, json};
use sha2::Sha256;
use sqlx::{FromRow, PgConnection, Postgres, QueryBuilder};
use uuid::Uuid;

use crate::{
    catalog,
    db::{self, Acl},
    error::{Error, Result},
    ledger::{self, Key},
    wire::{self, Date, Instant, Qty},
};

pub type Params = BTreeMap<String, String>;

pub fn parameters(route: &str, text: Option<&str>) -> Result<Params> {
    let (allowed, required): (&[&str], &[&str]) = match route {
        "/scan" => (&["code"], &["code"]),
        "/balances" | "/fefo" => (&["placeId", "itemId", "asOf"], &["placeId", "itemId"]),
        "/losses" => (&["placeId", "asOf"], &["placeId"]),
        "/holdings" => (
            &[
                "placeId",
                "itemId",
                "lotId",
                "unitId",
                "condition",
                "expiry",
                "q",
                "asOf",
                "cursor",
                "limit",
            ],
            &[],
        ),
        _ => (&[], &[]),
    };
    let mut result = Params::new();
    let mut errors = BTreeMap::new();
    for pair in text
        .unwrap_or_default()
        .split('&')
        .filter(|part| !part.is_empty())
    {
        let (name, value) = pair.split_once('=').unwrap_or((pair, ""));
        let name = decode_parameter(name).ok_or_else(|| Error::invalid(""))?;
        let path = wire::pointer("", &name);
        let Some(value) = decode_parameter(value) else {
            errors.insert(path, "INVALID_FIELD");
            continue;
        };
        let valid = allowed.contains(&name.as_str())
            && !value.contains('\0')
            && match name.as_str() {
                "placeId" | "itemId" | "lotId" | "unitId" => wire::id(&value).is_some(),
                "asOf" => wire::instant(&value).is_some(),
                "condition" => matches!(value.as_str(), "fit" | "damaged"),
                "expiry" => matches!(
                    value.as_str(),
                    "none" | "valid" | "expired" | "uncertain" | "unknown"
                ),
                "limit" => page_limit(&value).is_some(),
                "q" | "code" => !value.is_empty(),
                _ => true,
            };
        if name == "asOf"
            && let Some(at) = wire::instant(&value)
            && !wire::site_range(at)
        {
            errors.entry(path.clone()).or_insert("INVALID_TIME");
        }
        if result.insert(name, value).is_some() || !valid {
            errors.insert(path, "INVALID_FIELD");
        }
    }
    for name in required {
        if !result.contains_key(*name) {
            errors
                .entry(wire::pointer("", name))
                .or_insert("INVALID_FIELD");
        }
    }
    match errors.into_iter().next() {
        Some((path, code)) => Err(Error::at(code, path)),
        None => Ok(result),
    }
}

fn decode_parameter(text: &str) -> Option<String> {
    percent_encoding::percent_decode_str(&text.replace('+', " "))
        .decode_utf8()
        .ok()
        .map(|text| text.into_owned())
}

fn page_limit(value: &str) -> Option<i64> {
    value
        .parse::<i64>()
        .ok()
        .filter(|n| (1..=200).contains(n) && n.to_string() == value)
}

fn parse_id(params: &Params, name: &str) -> Result<Option<Uuid>> {
    params
        .get(name)
        .map(|text| wire::id(text).ok_or_else(|| Error::invalid(format!("/{name}"))))
        .transpose()
}

fn parse_time(params: &Params) -> Result<Option<Instant>> {
    params
        .get("asOf")
        .map(|text| wire::instant(text).ok_or_else(|| Error::invalid("/asOf")))
        .transpose()
}

fn parse_required_id(params: &Params, name: &str) -> Result<Uuid> {
    parse_id(params, name)?.ok_or_else(|| Error::invalid(format!("/{name}")))
}

pub async fn event_scope(db: &mut PgConnection, acl: &Acl, id: i64) -> Result<()> {
    let places = db::event_scope_places(db, &[id]).await?;
    if places.iter().any(|place| !acl.can_read(*place)) {
        return Err(Error::code("NOT_FOUND"));
    }
    Ok(())
}

pub async fn event(db: &mut PgConnection, acl: &Acl, id: i64) -> Result<Value> {
    event_scope(db, acl, id).await?;
    ledger::posted(db, id).await
}

#[derive(FromRow)]
struct LoanLine {
    id: Uuid,
    origin: Uuid,
    item_id: Uuid,
    lot_id: Option<Uuid>,
    tracked_unit_id: Option<Uuid>,
    lent: Qty,
    remaining: Qty,
}

pub async fn loan(db: &mut PgConnection, acl: &Acl, id: i64, cutoff: Instant) -> Result<Value> {
    event_scope(db, acl, id).await?;
    let (member, due): (Uuid, Option<Date>) = sqlx::query_as(
        "SELECT l.member_id,l.due_on FROM loan l JOIN event e ON e.id=l.checkout_id
            WHERE l.checkout_id=$1 AND e.effective_at<=$2",
    )
    .bind(id)
    .bind(cutoff)
    .fetch_optional(&mut *db)
    .await?
    .ok_or_else(|| Error::code("NOT_FOUND"))?;
    let rows: Vec<LoanLine> = sqlx::query_as(
        "SELECT l.id,l.source_place_id AS origin,a.item_id,a.lot_id,a.tracked_unit_id,
        l.lent::numeric,(SELECT coalesce(sum(d.qty),0) FROM loan_delta d JOIN event e ON e.id=d.event_id
        WHERE d.loan_allocation_id=l.id AND e.effective_at<=$2) AS remaining
        FROM loan_allocation l JOIN allocation a ON
        (a.event_id,a.line_no,a.allocation_no)=(l.checkout_id,l.line_no,l.allocation_no)
        WHERE l.checkout_id=$1 ORDER BY l.line_no,l.allocation_no",
    )
    .bind(id)
    .bind(cutoff)
    .fetch_all(db)
    .await?;
    if rows.iter().any(|row| !acl.can_read(row.origin)) {
        return Err(Error::code("NOT_FOUND"));
    }
    let allocations: Vec<_>=rows.into_iter().map(|row|json!({"id":row.id,"origin":row.origin,"itemId":row.item_id,
        "lotId":row.lot_id,"unitId":row.tracked_unit_id,"lent":wire::decimal(&row.lent),"remaining":wire::decimal(&row.remaining)})).collect();
    Ok(
        json!({"checkoutId":id.to_string(),"memberId":member,"dueOn":due.map(|date|date.to_string()),"allocations":allocations}),
    )
}

#[derive(Default)]
pub struct Filter {
    pub place: Option<Uuid>,
    pub item: Option<Uuid>,
    pub lot: Option<Uuid>,
    pub unit: Option<Uuid>,
    condition: Option<String>,
    expiry: Option<String>,
    q: Option<String>,
    pub cutoff: Option<Instant>,
}

impl Filter {
    pub fn parse(params: &Params) -> Result<Self> {
        Ok(Self {
            place: parse_id(params, "placeId")?,
            item: parse_id(params, "itemId")?,
            lot: parse_id(params, "lotId")?,
            unit: parse_id(params, "unitId")?,
            condition: params.get("condition").cloned(),
            expiry: params.get("expiry").cloned(),
            q: params.get("q").map(|text| text.to_ascii_lowercase()),
            cutoff: parse_time(params)?,
        })
    }

    fn hash(&self) -> String {
        wire::digest(&wire::canonical(&json!({
            "placeId":self.place,"itemId":self.item,"lotId":self.lot,"unitId":self.unit,"condition":self.condition,
            "expiry":self.expiry,"q":self.q,"asOf":self.cutoff.map(wire::timestamp)
        })))
    }
}

#[derive(FromRow)]
pub struct Page {
    #[sqlx(flatten)]
    key: Key,
    holding_id: i64,
    qty: Qty,
    base_unit: String,
    code: String,
    name: String,
    expiry: String,
}

impl Page {
    fn tuple(&self) -> Value {
        json!([
            self.key.place_id,
            self.key.item_id,
            self.key.condition,
            self.key.lot_id,
            self.key.unit_id,
            self.holding_id.to_string()
        ])
    }

    pub fn response(&self) -> Value {
        json!({"placeId":self.key.place_id,"itemId":self.key.item_id,"lotId":self.key.lot_id,"unitId":self.key.unit_id,
            "condition":self.key.condition,"holdingId":self.holding_id.to_string(),"qty":wire::decimal(&self.qty),
            "baseUnit":self.base_unit,"itemCode":self.code,"itemName":self.name,"expiry":self.expiry})
    }
}

type CursorKey = (Key, i64);
type HmacSha256 = Hmac<Sha256>;

fn encode_cursor(actor: Uuid, hash: &str, tuple: Value, secret: &[u8; 32]) -> String {
    let bytes = wire::canonical(&json!({"actor":actor,"filter":hash,"key":tuple,"v":1}));
    let mut mac = HmacSha256::new_from_slice(secret).unwrap();
    mac.update(&bytes);
    format!(
        "{}.{}",
        URL_SAFE_NO_PAD.encode(bytes),
        URL_SAFE_NO_PAD.encode(mac.finalize().into_bytes())
    )
}

fn decode_cursor(text: &str, actor: Uuid, hash: &str, secret: &[u8; 32]) -> Option<CursorKey> {
    if text.len() > 1024 {
        return None;
    }
    let (payload, auth) = text.split_once('.')?;
    let bytes = URL_SAFE_NO_PAD.decode(payload).ok()?;
    let mac_bytes = URL_SAFE_NO_PAD.decode(auth).ok()?;
    let mut mac = HmacSha256::new_from_slice(secret).ok()?;
    mac.update(&bytes);
    mac.verify_slice(&mac_bytes).ok()?;
    let parsed: Value = serde_json::from_slice(&bytes).ok()?;
    let tuple = parsed["key"].as_array()?;
    if tuple.len() != 6 || encode_cursor(actor, hash, parsed["key"].clone(), secret) != text {
        return None;
    }
    let cond = tuple[2].as_str()?;
    if cond != "fit" && cond != "damaged" {
        return None;
    }
    let nullable = |value: &Value| {
        if value.is_null() {
            Some(None)
        } else {
            wire::id(value.as_str()?).map(Some)
        }
    };
    Some((
        Key {
            place_id: wire::id(tuple[0].as_str()?)?,
            item_id: wire::id(tuple[1].as_str()?)?,
            condition: cond.to_owned(),
            lot_id: nullable(&tuple[3])?,
            unit_id: nullable(&tuple[4])?,
        },
        wire::event_id(tuple[5].as_str()?)?,
    ))
}

async fn historical(db: &mut PgConnection, filter: &Filter, cutoff: Instant) -> Result<bool> {
    if filter.cutoff.is_some() {
        return Ok(true);
    }
    // The injected clock can run earlier than already committed events.
    Ok(
        sqlx::query_scalar("SELECT EXISTS(SELECT 1 FROM event WHERE effective_at>$1)")
            .bind(cutoff)
            .fetch_one(db)
            .await?,
    )
}

fn select_quantities(
    builder: &mut QueryBuilder<Postgres>,
    use_history: bool,
    leaves: Vec<Uuid>,
    filter: &Filter,
    cutoff: Instant,
) {
    builder.push("WITH scoped AS (SELECT h.*");
    if use_history {
        builder.push(
            ", sum(sd.qty) AS balance FROM holding h JOIN stock_delta sd ON sd.holding_id=h.id",
        );
    } else {
        builder.push(", h.qty::numeric AS balance FROM holding h");
    }
    builder
        .push(" WHERE h.place_id=ANY(")
        .push_bind(leaves)
        .push(")");
    if use_history {
        builder.push(" AND sd.effective_at<=").push_bind(cutoff);
    } else {
        builder.push(" AND h.qty>0");
    }
    if let Some(item) = filter.item {
        builder.push(" AND h.item_id=").push_bind(item);
    }
    if let Some(lot) = filter.lot {
        builder.push(" AND h.lot_id=").push_bind(lot);
    }
    if let Some(unit) = filter.unit {
        builder.push(" AND h.tracked_unit_id=").push_bind(unit);
    }
    if let Some(condition) = &filter.condition {
        builder
            .push(" AND h.condition=")
            .push_bind(condition.clone());
    }
    if let Some(q) = &filter.q {
        let text = format!(
            "%{}%",
            q.replace('\\', "\\\\")
                .replace('%', "\\%")
                .replace('_', "\\_")
        );
        builder
            .push(" AND h.item_id IN (SELECT id FROM item WHERE lower(name COLLATE \"C\") LIKE ")
            .push_bind(text.clone())
            .push(" UNION SELECT item_id FROM item_code WHERE lower(code) LIKE ")
            .push_bind(text)
            .push(")");
    }
    if use_history {
        builder.push(" GROUP BY h.id HAVING sum(sd.qty)>0");
    }
    builder.push(") ");
}

pub async fn browse(
    db: &mut PgConnection,
    acl: &Acl,
    actor: Uuid,
    now: Instant,
    params: &Params,
    secret: &[u8; 32],
    fefo: bool,
) -> Result<Value> {
    let filter = if fefo {
        Filter {
            item: Some(parse_required_id(params, "itemId")?),
            place: Some(parse_required_id(params, "placeId")?),
            condition: Some("fit".to_owned()),
            cutoff: parse_time(params)?,
            ..Filter::default()
        }
    } else {
        Filter::parse(params)?
    };
    let limit = params
        .get("limit")
        .and_then(|value| page_limit(value))
        .unwrap_or(50);
    let hash = filter.hash();
    let cursor = params
        .get("cursor")
        .map(|text| {
            decode_cursor(text, actor, &hash, secret).ok_or_else(|| Error::invalid("/cursor"))
        })
        .transpose()?;
    if let Some(place) = filter.place {
        acl.visible_place(place)?;
    }
    if let Some(item) = filter.item {
        catalog::visible_item(db, acl, item).await?;
    }
    let cutoff = filter.cutoff.unwrap_or(now);
    let mut rows = holdings(
        db,
        &filter,
        cutoff,
        Vec::from_iter(acl.visible_leaves(filter.place)),
        fefo,
        cursor,
        Some(limit),
    )
    .await?;
    if fefo {
        return Ok(json!({"rows":rows.iter().map(Page::response).collect::<Vec<_>>()}));
    }
    let next = if rows.len() > limit as usize {
        rows.pop();
        rows.last()
            .map(|row| encode_cursor(actor, &hash, row.tuple(), secret))
    } else {
        None
    };
    Ok(json!({"rows":rows.iter().map(Page::response).collect::<Vec<_>>(),"nextCursor":next}))
}

pub async fn holdings(
    db: &mut PgConnection,
    filter: &Filter,
    cutoff: Instant,
    leaves: Vec<Uuid>,
    fefo: bool,
    cursor: Option<CursorKey>,
    limit: Option<i64>,
) -> Result<Vec<Page>> {
    let day = cutoff.with_timezone(&New_York).date_naive();
    let use_history = historical(db, filter, cutoff).await?;
    let mut query = QueryBuilder::new("");
    select_quantities(&mut query, use_history, leaves, filter, cutoff);
    query.push(" , dated AS (SELECT h.place_id,h.item_id,h.lot_id,h.tracked_unit_id,h.condition,h.id AS holding_id,h.balance AS qty,
        i.base_unit,c.code,i.name,r.expiry_first,r.expiry_last,CASE WHEN h.lot_id IS NULL THEN 'none'
        WHEN r.expiry_last IS NULL THEN 'unknown' WHEN r.expiry_last < ").push_bind(day)
        .push(" THEN 'expired' WHEN r.expiry_first < ").push_bind(day).push(" AND r.expiry_first<>r.expiry_last THEN 'uncertain'
        ELSE 'valid' END AS expiry
        FROM scoped h JOIN item i ON i.id=h.item_id JOIN item_code c ON c.item_id=i.id AND c.canonical
        LEFT JOIN LATERAL (SELECT expiry_first,expiry_last FROM lot_revision WHERE lot_id=h.lot_id ORDER BY revision DESC LIMIT 1) r ON true)
        SELECT * FROM dated WHERE true");
    if let Some(expiry) = &filter.expiry {
        query.push(" AND expiry=").push_bind(expiry.clone());
    }
    if fefo {
        query.push(
            " AND lot_id IS NOT NULL AND expiry<>'expired'
            ORDER BY expiry_last NULLS LAST,expiry_first NULLS LAST,lot_id,place_id,holding_id",
        );
    } else {
        if let Some((key, holding)) = cursor {
            // Boolean null ranks keep null distinct even from the nil UUID.
            query.push(" AND (place_id,item_id,condition COLLATE \"C\",lot_id IS NOT NULL,coalesce(lot_id,'00000000-0000-0000-0000-000000000000'::uuid),
                tracked_unit_id IS NOT NULL,coalesce(tracked_unit_id,'00000000-0000-0000-0000-000000000000'::uuid),holding_id) > (")
                .push_bind(key.place_id).push(",").push_bind(key.item_id).push(",").push_bind(key.condition)
                .push(",").push_bind(key.lot_id.is_some()).push(",").push_bind(key.lot_id.unwrap_or_default())
                .push(",").push_bind(key.unit_id.is_some()).push(",").push_bind(key.unit_id.unwrap_or_default())
                .push(",").push_bind(holding).push(")");
        }
        query.push(" ORDER BY place_id,item_id,condition COLLATE \"C\",lot_id NULLS FIRST,tracked_unit_id NULLS FIRST,holding_id");
        if let Some(limit) = limit {
            query.push(" LIMIT ").push_bind(limit + 1);
        }
    }
    Ok(query.build_query_as().fetch_all(db).await?)
}

pub async fn balances(
    db: &mut PgConnection,
    acl: &Acl,
    now: Instant,
    params: &Params,
) -> Result<Value> {
    let item = parse_required_id(params, "itemId")?;
    let place = parse_required_id(params, "placeId")?;
    let filter = Filter {
        item: Some(item),
        place: Some(place),
        cutoff: parse_time(params)?,
        ..Filter::default()
    };
    let cutoff = filter.cutoff.unwrap_or(now);
    acl.visible_place(place)?;
    let item = catalog::visible_item(db, acl, item).await?;
    let leaves = Vec::from_iter(acl.visible_leaves(Some(place)));
    let use_history = historical(db, &filter, cutoff).await?;
    let mut query = QueryBuilder::new("");
    select_quantities(&mut query, use_history, leaves.clone(), &filter, cutoff);
    query.push(
        "SELECT coalesce(sum(balance) FILTER (WHERE condition='fit'),0),
        coalesce(sum(balance) FILTER (WHERE condition='damaged'),0) FROM scoped",
    );
    let (fit, damaged): (Qty, Qty) = query.build_query_as().fetch_one(&mut *db).await?;
    let outstanding: Qty = sqlx::query_scalar(
        "SELECT coalesce(sum(d.qty),0) FROM loan_delta d JOIN event e ON e.id=d.event_id
        JOIN loan_allocation l ON l.id=d.loan_allocation_id JOIN allocation a ON
        (a.event_id,a.line_no,a.allocation_no)=(l.checkout_id,l.line_no,l.allocation_no)
        WHERE l.source_place_id=ANY($1) AND a.item_id=$2 AND e.effective_at<=$3",
    )
    .bind(leaves)
    .bind(item.id)
    .bind(cutoff)
    .fetch_one(db)
    .await?;
    let on_hand = &fit + &damaged;
    let accounted = &on_hand + &outstanding;
    Ok(
        json!({"itemId":item.id,"baseUnit":item.base_unit,"fit":wire::decimal(&fit),"damaged":wire::decimal(&damaged),
        "onHand":wire::decimal(&on_hand),"outstanding":wire::decimal(&outstanding),"accounted":wire::decimal(&accounted)}),
    )
}

#[derive(FromRow)]
struct Loss {
    event_id: i64,
    line_no: i32,
    allocation_no: i32,
    origin: Uuid,
    item_id: Uuid,
    lot_id: Option<Uuid>,
    tracked_unit_id: Option<Uuid>,
    qty: Qty,
    kind: String,
}

pub async fn losses(
    db: &mut PgConnection,
    acl: &Acl,
    now: Instant,
    params: &Params,
) -> Result<Value> {
    let place = parse_required_id(params, "placeId")?;
    let cutoff = parse_time(params)?.unwrap_or(now);
    acl.visible_place(place)?;
    let rows: Vec<Loss>=sqlx::query_as("WITH losses AS (
        SELECT d.event_id,d.line_no,d.allocation_no,l.source_place_id AS origin,a.item_id,a.lot_id,a.tracked_unit_id,
            -d.qty AS qty,'loan' AS kind FROM loan_delta d JOIN loan_allocation l ON l.id=d.loan_allocation_id
            JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no)=(d.event_id,d.line_no,d.allocation_no) WHERE d.outcome='lost' AND l.source_place_id=ANY($1)
        UNION ALL
        SELECT d.event_id,d.line_no,d.allocation_no,h.place_id,h.item_id,h.lot_id,h.tracked_unit_id,-d.qty,'physical'
            FROM stock_delta d JOIN holding h ON h.id=d.holding_id JOIN event_line l USING(event_id,line_no)
            JOIN event e ON e.id=d.event_id
            WHERE l.purpose='loss' AND e.kind='issue' AND d.qty<0 AND h.place_id=ANY($1))
        SELECT l.* FROM losses l JOIN event e ON e.id=l.event_id WHERE e.effective_at<=$2 AND NOT EXISTS (
            SELECT 1 FROM event r WHERE r.kind='reverse' AND r.original_id=e.id AND r.effective_at<=$2)
        ORDER BY e.effective_at,e.id,l.line_no,l.allocation_no")
        .bind(Vec::from_iter(acl.visible_leaves(Some(place)))).bind(cutoff).fetch_all(db).await?;
    Ok(
        json!({"rows":rows.into_iter().map(|row|json!({"eventId":row.event_id.to_string(),"lineNo":row.line_no,
        "allocationNo":row.allocation_no,"origin":row.origin,"itemId":row.item_id,"lotId":row.lot_id,
        "unitId":row.tracked_unit_id,"qty":wire::decimal(&row.qty),"kind":row.kind})).collect::<Vec<_>>()}),
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn cursor_golden_and_binding() {
        let actor = wire::id("00000000-0000-4000-8000-000000000007").unwrap();
        let filter = Filter::default().hash();
        assert_eq!(
            &filter,
            "cf47413469ddd995845849b24f41f1f19e98e661339646a8574e62a5137d7106"
        );
        let tuple = json!([
            "00000000-0000-4000-8000-000000000001",
            "00000000-0000-4000-8000-000000000003",
            "fit",
            null,
            null,
            "42"
        ]);
        let cursor = encode_cursor(actor, &filter, tuple, &[0; 32]);
        assert_eq!(
            cursor,
            concat!(
                "eyJhY3RvciI6IjAwMDAwMDAwLTAwMDAtNDAwMC04MDAwLTAwMDAwMDAwMDAwNyIsImZpbHRlciI6ImNmNDc0MTM0NjlkZGQ5OTU",
                "4NDU4NDliMjRmNDFmMWYxOWU5OGU2NjEzMzk2NDZhODU3NGU2MmE1MTM3ZDcxMDYiLCJrZXkiOlsiMDAwMDAwMDAtMDAwMC00MDA",
                "wLTgwMDAtMDAwMDAwMDAwMDAxIiwiMDAwMDAwMDAtMDAwMC00MDAwLTgwMDAtMDAwMDAwMDAwMDAzIiwiZml0IixudWxsLG51bGw",
                "sIjQyIl0sInYiOjF9.RpJz3Dv-0vCak3VXYxIp3IVG_nRQI9vKjU6F40YrDHQ"
            )
        );
        assert_eq!(
            decode_cursor(&cursor, actor, &filter, &[0; 32]).unwrap().1,
            42
        );
        assert!(decode_cursor(&cursor, Uuid::nil(), &filter, &[0; 32]).is_none());
        assert!(decode_cursor(&cursor, actor, &filter, &[1; 32]).is_none());
        assert!(decode_cursor(&cursor, actor, "", &[0; 32]).is_none());
    }
}
