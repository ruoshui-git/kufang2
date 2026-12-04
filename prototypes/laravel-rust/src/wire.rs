use std::{
    collections::{BTreeMap, BTreeSet},
    fmt,
    sync::LazyLock,
};

use bigdecimal::BigDecimal;
use chrono::{DateTime, Datelike, NaiveDate, SecondsFormat, Utc};
use regex::Regex;
use serde::de::{Deserialize, Deserializer, MapAccess, SeqAccess, Visitor};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::error::{Error, Result};

pub type Instant = DateTime<Utc>;
pub type Date = NaiveDate;
pub type Qty = BigDecimal;

static DECIMAL: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"^-?(0|[1-9][0-9]*)([.][0-9]+)?$").unwrap());
static INSTANT: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(
    r"^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-5][0-9]([.][0-9]{1,6})?(Z|[+-]((0[0-9]|1[0-3]):[0-5][0-9]|14:00))$"
).unwrap()
});
static DATE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}$").unwrap());
static CODE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"^[A-Z0-9][A-Z0-9._:/-]{0,95}$").unwrap());

pub fn decimal(x: &Qty) -> String {
    x.normalized().to_plain_string()
}

pub fn representable(x: &Qty, scale: i64, bound: i64) -> bool {
    x.normalized().fractional_digit_count() <= scale
        && x > &Qty::from(-bound)
        && x < &Qty::from(bound)
}

pub fn quantity(x: &Qty, scale: i64) -> bool {
    representable(x, scale, 1_000_000_000_000_000)
}

pub fn instant(text: &str) -> Option<Instant> {
    if text.starts_with("0000") || text.ends_with("-00:00") || !INSTANT.is_match(text) {
        return None;
    }
    let value = DateTime::parse_from_rfc3339(text).ok()?.to_utc();
    (1..=9999).contains(&value.year()).then_some(value)
}

pub fn site_range(value: Instant) -> bool {
    static FLOOR: LazyLock<Instant> =
        LazyLock::new(|| instant("0001-01-01T04:56:02.000000Z").unwrap());
    static CEILING: LazyLock<Instant> =
        LazyLock::new(|| instant("9999-12-31T23:59:59.999999Z").unwrap());
    (*FLOOR..=*CEILING).contains(&value)
}

pub fn timestamp(value: Instant) -> String {
    value.to_rfc3339_opts(SecondsFormat::Micros, true)
}

pub fn date(text: &str) -> Option<Date> {
    if !DATE.is_match(text) || text.starts_with("0000") {
        return None;
    }
    Date::parse_from_str(text, "%Y-%m-%d").ok()
}

pub fn id(text: &str) -> Option<Uuid> {
    Uuid::parse_str(text)
        .ok()
        .filter(|id| id.hyphenated().to_string() == text)
}

pub fn event_id(text: &str) -> Option<i64> {
    if !text.starts_with(['1', '2', '3', '4', '5', '6', '7', '8', '9'])
        || !text.bytes().all(|byte| byte.is_ascii_digit())
    {
        return None;
    }
    text.parse().ok()
}

pub fn digest(bytes: &[u8]) -> String {
    hex::encode(Sha256::digest(bytes))
}

pub fn canonical(value: &Value) -> Vec<u8> {
    serde_json_canonicalizer::to_vec(value).expect("finite JSON with normalized scalar values")
}

// Decode recursively before auth to distinguish malformed syntax from valid
// JSON with an ambiguous object member. No duplicate reaches normalization.
#[derive(Clone)]
pub struct Parsed {
    pub value: Value,
}

pub fn parse(bytes: &[u8]) -> Result<Parsed> {
    let mut decoder = serde_json::Deserializer::from_slice(bytes);
    let Node(value, duplicates) =
        Node::deserialize(&mut decoder).map_err(|_| Error::code("BAD_JSON"))?;
    decoder.end().map_err(|_| Error::code("BAD_JSON"))?;
    if !duplicates.is_empty() {
        return Err(Error::code("BAD_JSON"));
    }
    Ok(Parsed { value })
}

struct Node(Value, Vec<String>);

impl<'de> Deserialize<'de> for Node {
    fn deserialize<D: Deserializer<'de>>(decoder: D) -> std::result::Result<Self, D::Error> {
        struct Tree;
        impl<'de> Visitor<'de> for Tree {
            type Value = Node;

            fn expecting(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
                f.write_str("a JSON value")
            }

            fn visit_bool<E: serde::de::Error>(self, value: bool) -> std::result::Result<Node, E> {
                Ok(Node(json!(value), vec![]))
            }

            fn visit_i64<E: serde::de::Error>(self, value: i64) -> std::result::Result<Node, E> {
                Ok(Node(json!(value), vec![]))
            }

            fn visit_u64<E: serde::de::Error>(self, value: u64) -> std::result::Result<Node, E> {
                Ok(Node(json!(value), vec![]))
            }

            fn visit_f64<E: serde::de::Error>(self, value: f64) -> std::result::Result<Node, E> {
                let n = serde_json::Number::from_f64(value)
                    .ok_or_else(|| E::custom("non-finite number"))?;
                Ok(Node(Value::Number(n), vec![]))
            }

            fn visit_str<E: serde::de::Error>(self, value: &str) -> std::result::Result<Node, E> {
                Ok(Node(json!(value), vec![]))
            }

            fn visit_unit<E: serde::de::Error>(self) -> std::result::Result<Node, E> {
                Ok(Node(Value::Null, vec![]))
            }

            fn visit_seq<A: SeqAccess<'de>>(
                self,
                mut seq: A,
            ) -> std::result::Result<Node, A::Error> {
                let mut values = Vec::new();
                let mut duplicates = Vec::new();
                while let Some(Node(value, repeated)) = seq.next_element()? {
                    let index = values.len();
                    duplicates.extend(repeated.into_iter().map(|path| format!("/{index}{path}")));
                    values.push(value);
                }
                Ok(Node(Value::Array(values), duplicates))
            }

            fn visit_map<A: MapAccess<'de>>(
                self,
                mut map: A,
            ) -> std::result::Result<Node, A::Error> {
                let mut values = Map::new();
                let mut duplicates = Vec::new();
                while let Some((key, Node(value, repeated))) = map.next_entry::<String, Node>()? {
                    let path = pointer("", &key);
                    duplicates.extend(repeated.into_iter().map(|child| format!("{path}{child}")));
                    if values.insert(key, value).is_some() {
                        duplicates.push(path);
                    }
                }
                Ok(Node(Value::Object(values), duplicates))
            }
        }
        decoder.deserialize_any(Tree)
    }
}

pub fn pointer(parent: &str, field: &str) -> String {
    format!("{parent}/{}", field.replace('~', "~0").replace('/', "~1"))
}

#[derive(Clone, Copy)]
enum Kind {
    Id,
    Event,
    Text,
    Nonempty,
    Code,
    Currency,
    Date,
    Instant,
    Qty,
    Factor,
    Bool,
    Int,
    Version,
    Digest,
    Enum(&'static [&'static str]),
    Object(&'static str),
    Document,
    Array(&'static str, usize, Sort),
}

#[derive(Clone, Copy)]
enum Sort {
    Positional,
    Scalar,
    Field(&'static str),
    Numeric(&'static str),
    Grant,
    Holding,
}

#[derive(Clone, Copy)]
enum DefaultValue {
    Required,
    Null,
    False,
    Array,
}

use DefaultValue::{False, Null, Required};
use Kind::*;
use Sort::{Field, Grant, Holding, Numeric, Positional, Scalar};
type Rule = (&'static str, Kind, DefaultValue);

const CONDITION: Kind = Enum(&["fit", "damaged"]);
const AT: &[Rule] = &[
    ("effectiveAt", Instant, Null),
    ("note", Text, Null),
    ("replacesCorrectionId", Event, Null),
];
const LINE: &[Rule] = &[
    ("itemId", Id, Required),
    ("entryUnit", Text, Required),
    ("qty", Qty, Required),
    (
        "allocations",
        Array("allocation", 5000, Positional),
        Required,
    ),
];
const DAMAGE_FROM: Rule = (
    "damageFrom",
    Array("damage source", 5000, Numeric("deltaId")),
    DefaultValue::Array,
);

fn fields(shape: &str) -> Vec<Rule> {
    let own: &[Rule] = match shape {
        "holding" => &[
            ("placeId", Id, Required),
            ("itemId", Id, Required),
            ("lotId", Id, Null),
            ("unitId", Id, Null),
            ("condition", CONDITION, Required),
        ],
        "damage source" => &[("deltaId", Event, Required), ("qty", Qty, Required)],
        "allocation" => &[
            ("lotId", Id, Null),
            ("unitId", Id, Null),
            ("qty", Qty, Required),
            DAMAGE_FROM,
        ],
        "receipt line" => &[("to", Id, Required)],
        "issue line" => &[
            ("from", Id, Required),
            ("condition", CONDITION, Required),
            ("confirmExpired", Bool, False),
        ],
        "transfer line" => &[
            ("from", Id, Required),
            ("to", Id, Required),
            ("condition", CONDITION, Required),
        ],
        "checkout line" => &[
            ("from", Id, Required),
            (
                "loanAllocationIds",
                Array("uuid", 5000, Positional),
                Required,
            ),
        ],
        "condition line" => &[("from", Id, Required), ("to", Id, Required)],
        "settlement line" => &[
            ("loanAllocationId", Id, Required),
            ("memberId", Id, Required),
            ("qty", Qty, Required),
            ("lotId", Id, Null),
            ("unitId", Id, Null),
            ("outcome", Enum(&["returned", "damaged", "lost"]), Required),
            ("to", Id, Null),
        ],
        "declared" => &[("amount", Qty, Required), ("currency", Currency, Required)],
        "evidence" => &[
            ("uploadId", Id, Required),
            ("filename", Text, Required),
            ("required", Bool, Required),
        ],
        "POST /receipts" => &[
            ("donorId", Id, Null),
            ("declared", Object("declared"), Null),
            ("lines", Array("receipt line", 1000, Positional), Required),
            (
                "evidence",
                Array("evidence", 5000, Field("uploadId")),
                DefaultValue::Array,
            ),
        ],
        "POST /issues" => &[
            (
                "purpose",
                Enum(&["distribution", "dispose", "loss"]),
                Required,
            ),
            ("lines", Array("issue line", 1000, Positional), Required),
        ],
        "POST /transfers" => &[("lines", Array("transfer line", 1000, Positional), Required)],
        "POST /loans" => &[
            ("memberId", Id, Required),
            ("dueOn", Date, Null),
            ("lines", Array("checkout line", 1000, Positional), Required),
        ],
        "POST /settlements" => &[(
            "lines",
            Array("settlement line", 1000, Positional),
            Required,
        )],
        "POST /damage" | "POST /repairs" => {
            &[("lines", Array("condition line", 1000, Positional), Required)]
        }
        "POST /events/{E}/corrections" => &[
            ("mode", Enum(&["reverse", "adjust", "provenance"]), Required),
            ("reason", Nonempty, Required),
            (
                "adjustments",
                Array("adjustment", 1000, Holding),
                DefaultValue::Array,
            ),
        ],
        "POST /custody-recoveries" => &[
            ("unitId", Id, Required),
            ("sourceEventId", Event, Required),
            ("loanAllocationId", Id, Null),
            ("fromState", Enum(&["on_loan", "lost"]), Required),
            ("to", Id, Required),
            ("condition", CONDITION, Required),
            ("reason", Nonempty, Required),
        ],
        "adjustment" => &[
            ("key", Object("holding"), Required),
            ("delta", Qty, Required),
            DAMAGE_FROM,
        ],
        "observation" => &[
            ("key", Object("holding"), Required),
            ("qty", Qty, Required),
            ("reason", Text, Null),
            DAMAGE_FROM,
        ],
        "target" => &[("key", Object("holding"), Required), ("qty", Qty, Required)],
        "POST /counts" => &[
            ("id", Id, Required),
            ("observedAt", Instant, Null),
            ("placeIds", Array("uuid", 1000, Scalar), Required),
            (
                "observations",
                Array("observation", 1000, Holding),
                Required,
            ),
        ],
        "POST /counts/{id}/confirm" => &[("reviewDigest", Digest, Required)],
        "POST /openings/replace" => &[
            ("roomId", Id, Required),
            ("expectedRevision", Int, Required),
            ("targets", Array("target", 1000, Holding), Required),
        ],
        "POST /rooms/{id}/go-live" | "POST /places/{id}/retire" => {
            &[("expectedRevision", Int, Required)]
        }
        "POST /items" => &[("id", Id, Required)],
        "PUT /items/{id}" => &[
            ("expectedVersion", Version, Required),
            ("retired", Bool, Required),
            ("aliases", Array("code", 5000, Scalar), DefaultValue::Array),
        ],
        "item" => &[
            ("code", Code, Required),
            ("aliases", Array("code", 5000, Scalar), Required),
            ("name", Text, Required),
            ("description", Text, Required),
            ("category", Text, Null),
            ("variant", Text, Null),
            ("baseUnit", Text, Required),
            ("tracking", Enum(&["none", "lot", "serial"]), Required),
            ("isSet", Bool, Required),
            ("compositionNote", Text, Null),
            (
                "conversions",
                Array("conversion", 5000, Field("entryUnit")),
                Required,
            ),
        ],
        "conversion" => &[("entryUnit", Text, Required), ("factor", Factor, Required)],
        "lot" => &[
            ("manufacturedOn", Date, Null),
            (
                "precision",
                Enum(&["day", "month", "range", "unknown"]),
                Required,
            ),
            ("first", Date, Null),
            ("last", Date, Null),
            ("sourceNote", Text, Null),
        ],
        "POST /lots" => &[
            ("id", Id, Required),
            ("itemId", Id, Required),
            ("code", Text, Required),
        ],
        "PUT /lots/{id}" => &[("expectedVersion", Version, Required)],
        "POST /units/tracked" => &[
            ("id", Id, Required),
            ("itemId", Id, Required),
            ("assetTag", Text, Required),
            ("manufacturerSerial", Text, Null),
        ],
        "POST /drafts" => &[
            ("id", Id, Required),
            ("kind", Enum(&["receipt", "issue", "transfer"]), Required),
            ("input", Document, Required),
        ],
        "PUT /drafts/{id}" => &[
            ("expectedVersion", Version, Required),
            ("input", Document, Required),
        ],
        "DELETE /drafts/{id}" | "POST /drafts/{id}/confirm" | "POST /drafts/{id}/queue" => {
            &[("expectedVersion", Version, Required)]
        }
        "POST /approvals" => &[
            ("id", Id, Required),
            (
                "command",
                Enum(&["dispose", "stock_loss", "count_confirm", "correction"]),
                Required,
            ),
            ("input", Document, Required),
        ],
        "POST /approvals/{id}/approve" => &[("basisDigest", Digest, Required)],
        "approval count" => &[
            ("countId", Id, Required),
            ("reviewDigest", Digest, Required),
        ],
        "approval correction" => &[
            ("originalId", Event, Required),
            ("correction", Document, Required),
        ],
        "POST /uploads" => &[
            ("digest", Digest, Required),
            ("mediaType", Enum(&["image/jpeg", "image/png"]), Required),
        ],
        "POST /reports" => &[("filters", Object("holdings filter"), Required)],
        "holdings filter" => &[
            ("placeId", Id, Null),
            ("itemId", Id, Null),
            ("lotId", Id, Null),
            ("unitId", Id, Null),
            ("condition", CONDITION, Null),
            (
                "expiry",
                Enum(&["none", "valid", "expired", "uncertain", "unknown"]),
                Null,
            ),
            ("q", Text, Null),
            ("asOf", Instant, Null),
        ],
        "PUT /admin/grants" => &[
            ("accountId", Id, Required),
            ("grants", Array("grant", 5000, Grant), Required),
        ],
        "grant" => &[
            (
                "name",
                Enum(&[
                    "read",
                    "receipt",
                    "issue",
                    "dispose",
                    "transfer",
                    "lend",
                    "settle",
                    "damage",
                    "repair",
                    "count",
                    "adjust",
                    "correct",
                    "recover_custody",
                    "backdate",
                    "commission",
                    "retire_place",
                    "approve",
                    "report",
                    "attach",
                    "catalog_read",
                    "catalog_write",
                    "manage_grants",
                ]),
                Required,
            ),
            ("placeId", Id, Null),
            ("mode", Enum(&["deny", "direct", "approval"]), Required),
        ],
        _ => unreachable!("known wire shape: {shape}"),
    };
    let shared = match shape {
        "receipt line" | "issue line" | "transfer line" | "checkout line" | "condition line" => {
            LINE.to_vec()
        }
        "POST /receipts"
        | "POST /issues"
        | "POST /transfers"
        | "POST /loans"
        | "POST /settlements"
        | "POST /repairs"
        | "POST /damage"
        | "POST /events/{E}/corrections"
        | "POST /custody-recoveries" => AT.to_vec(),
        "POST /items" | "PUT /items/{id}" => fields("item"),
        "POST /lots" | "PUT /lots/{id}" => fields("lot"),
        _ => vec![],
    };
    shared.into_iter().chain(own.iter().copied()).collect()
}

fn unique_key(value: &Value, sort: Sort) -> Vec<String> {
    let text = |field: &str| value[field].as_str().unwrap_or("").to_owned();
    match sort {
        Positional => vec![],
        Scalar => vec![value.as_str().unwrap_or("").to_owned()],
        Field(field) => vec![text(field)],
        Numeric(field) => vec![format!(
            "{:019}",
            value[field].as_str().and_then(event_id).unwrap_or_default()
        )],
        Grant => vec![text("name"), text("placeId")],
        Holding => ["placeId", "itemId", "condition", "lotId", "unitId"]
            .iter()
            .map(|k| value["key"][k].as_str().unwrap_or("").to_owned())
            .collect(),
    }
}

type Violations = Vec<(String, &'static str)>;

fn invalid_field(errors: &mut Violations, path: String) {
    errors.push((path, "INVALID_FIELD"));
}

fn normalize_value(
    value: &mut Value,
    kind: Kind,
    path: &str,
    errors: &mut Violations,
) -> Result<()> {
    let mut replacement = None;
    let valid = match kind {
        Object(shape) => {
            if let Some(object) = value.as_object_mut() {
                let rules: BTreeMap<_, _> = fields(shape)
                    .into_iter()
                    .map(|(name, kind, default)| (name, (kind, default)))
                    .collect();
                for key in object
                    .keys()
                    .filter(|key| !rules.contains_key(key.as_str()))
                {
                    invalid_field(errors, pointer(path, key));
                }
                for (field, (kind, default)) in rules {
                    let field_path = pointer(path, field);
                    if !object.contains_key(field) {
                        let default = match default {
                            Required => {
                                invalid_field(errors, field_path);
                                continue;
                            }
                            Null => Value::Null,
                            False => json!(false),
                            DefaultValue::Array => json!([]),
                        };
                        object.insert(field.to_owned(), default);
                    }
                    let child = object.get_mut(field).unwrap();
                    if !(child.is_null() && matches!(default, Null)) {
                        normalize_value(child, kind, &field_path, errors)?;
                    }
                }
                true
            } else {
                false
            }
        }
        Kind::Array(shape, max, sort) => {
            if let Some(array) = value.as_array_mut() {
                if array.len() > max {
                    return Err(Error::code("LIMIT"));
                }
                let kind = match shape {
                    "uuid" => Id,
                    "code" => Code,
                    _ => Object(shape),
                };
                let mut keys = BTreeSet::new();
                let error_count = errors.len();
                for (index, child) in array.iter_mut().enumerate() {
                    let row_path = pointer(path, &index.to_string());
                    let before = errors.len();
                    normalize_value(child, kind, &row_path, errors)?;
                    if !matches!(sort, Positional)
                        && before == errors.len()
                        && !keys.insert(unique_key(child, sort))
                    {
                        invalid_field(errors, row_path);
                    }
                }
                if !matches!(sort, Positional) && error_count == errors.len() {
                    array.sort_by_cached_key(|value| unique_key(value, sort));
                }
                true
            } else {
                false
            }
        }
        Document => value.is_object(),
        Bool => value.is_boolean(),
        Int | Version => value
            .as_u64()
            .is_some_and(|v| v <= i32::MAX as u64 && (!matches!(kind, Version) || v > 0)),
        scalar => value.as_str().is_some_and(|s| {
            if s.contains('\0') {
                return false;
            }
            match scalar {
                Id => id(s).is_some(),
                Event => event_id(s).is_some(),
                Text => true,
                Nonempty => !s.trim().is_empty(),
                Code => CODE.is_match(s),
                Currency => s.len() == 3 && s.bytes().all(|b| b.is_ascii_uppercase()),
                Date => date(s).is_some(),
                Instant => instant(s)
                    .map(|value| {
                        if !site_range(value) {
                            errors.push((path.to_owned(), "INVALID_TIME"));
                        }
                        replacement = Some(timestamp(value));
                    })
                    .is_some(),
                Digest => {
                    s.len() == 64
                        && s.bytes()
                            .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
                }
                Qty | Factor => {
                    if !DECIMAL.is_match(s) {
                        return false;
                    }
                    let trimmed = if s.contains('.') {
                        s.trim_end_matches('0').trim_end_matches('.')
                    } else {
                        s
                    };
                    if trimmed.len() > 24 {
                        return false;
                    }
                    let Ok(x) = trimmed.parse::<BigDecimal>() else {
                        return false;
                    };
                    let valid = match scalar {
                        Qty => quantity(&x, 6),
                        _ => x > 0 && representable(&x, 12, 1_000_000_000),
                    };
                    if valid {
                        replacement = Some(decimal(&x));
                    }
                    valid
                }
                Enum(options) => options.contains(&s),
                _ => unreachable!(),
            }
        }),
    };
    if let Some(text) = replacement {
        *value = json!(text);
    }
    if !valid {
        invalid_field(errors, path.to_owned());
    }
    Ok(())
}

fn nul_values(value: &Value, path: &str, errors: &mut Violations) {
    match value {
        Value::String(text) if text.contains('\0') => invalid_field(errors, path.to_owned()),
        Value::Array(rows) => {
            for (index, row) in rows.iter().enumerate() {
                nul_values(row, &pointer(path, &index.to_string()), errors);
            }
        }
        Value::Object(fields) => {
            for (key, value) in fields {
                nul_values(value, &pointer(path, key), errors);
            }
        }
        _ => (),
    }
}

pub fn normalize(command: &'static str, parsed: Parsed) -> Result<Value> {
    normalize_nested(command, parsed, None)
}

pub fn draft_command(kind: &str) -> Option<&'static str> {
    match kind {
        "receipt" => Some("POST /receipts"),
        "issue" => Some("POST /issues"),
        "transfer" => Some("POST /transfers"),
        _ => None,
    }
}

pub fn normalize_nested(
    command: &'static str,
    mut parsed: Parsed,
    draft: Option<&str>,
) -> Result<Value> {
    let mut errors: Violations = vec![];
    if command == "POST /counts"
        && let Some(places) = parsed.value["placeIds"].as_array()
    {
        let selected: BTreeSet<_> = places
            .iter()
            .filter_map(|place| id(place.as_str()?))
            .collect();
        for (index, row) in parsed.value.array("observations").iter().enumerate() {
            if row["key"]
                .opt_uuid("placeId")
                .is_some_and(|place| !selected.contains(&place))
            {
                invalid_field(&mut errors, format!("/observations/{index}/key/placeId"));
            }
        }
    }
    if command == "PUT /admin/grants" {
        for (index, grant) in parsed.value.array("grants").iter().enumerate() {
            let name = grant.opt_text("name");
            if matches!(
                name,
                Some("catalog_read" | "catalog_write" | "manage_grants")
            ) && grant.opt_uuid("placeId").is_some()
            {
                invalid_field(&mut errors, format!("/grants/{index}/placeId"));
            }
            if grant["mode"] == "approval" && !matches!(name, Some("adjust" | "dispose")) {
                invalid_field(&mut errors, format!("/grants/{index}/mode"));
            }
        }
    }
    if matches!(command, "POST /items" | "PUT /items/{id}") {
        if let Some(code) = parsed.value.opt_text("code") {
            for (index, alias) in parsed.value.array("aliases").iter().enumerate() {
                if alias == code {
                    invalid_field(&mut errors, format!("/aliases/{index}"));
                }
            }
        }
        if let Some(base) = parsed.value.opt_text("baseUnit") {
            for (index, conversion) in parsed.value.array("conversions").iter().enumerate() {
                if conversion["entryUnit"] == base {
                    invalid_field(&mut errors, format!("/conversions/{index}/entryUnit"));
                }
            }
        }
    }
    if command == "PUT /drafts/{id}" && draft.is_none() {
        // The draft update envelope treats input as opaque until its owner
        // and current visibility have been checked.
        if let Some(fields) = parsed.value.as_object() {
            for (key, value) in fields.iter().filter(|(key, _)| *key != "input") {
                nul_values(value, &pointer("", key), &mut errors);
            }
        }
    } else {
        nul_values(&parsed.value, "", &mut errors);
    }
    normalize_value(&mut parsed.value, Object(command), "", &mut errors)?;
    let nested = match command {
        "POST /drafts" => parsed
            .value
            .opt_text("kind")
            .and_then(draft_command)
            .map(|shape| ("input", shape)),
        "PUT /drafts/{id}" => draft.and_then(draft_command).map(|shape| ("input", shape)),
        "POST /approvals" => match parsed.value.opt_text("command") {
            Some("dispose" | "stock_loss") => Some(("input", "POST /issues")),
            Some("count_confirm") => Some(("input", "approval count")),
            Some("correction") => Some(("input", "approval correction")),
            _ => None,
        },
        "approval correction" => Some(("correction", "POST /events/{E}/corrections")),
        _ => None,
    };
    if let Some((field, shape)) = nested
        && let Some(value) = parsed.value.get_mut(field).filter(|v| v.is_object())
    {
        match normalize(
            shape,
            Parsed {
                value: value.clone(),
            },
        ) {
            Ok(normalized) => *value = normalized,
            Err(Error::Wire(code, path)) if code != "LIMIT" => {
                errors.push((format!("/{field}{}", path.unwrap_or_default()), code));
            }
            Err(error) => return Err(error),
        }
    }
    if command == "POST /approvals" {
        match parsed.value.opt_text("command") {
            Some("dispose")
                if parsed.value["input"]["purpose"].is_string()
                    && parsed.value["input"]["purpose"] != "dispose" =>
            {
                invalid_field(&mut errors, "/input/purpose".to_owned())
            }
            Some("stock_loss")
                if parsed.value["input"]["purpose"].is_string()
                    && parsed.value["input"]["purpose"] != "loss" =>
            {
                invalid_field(&mut errors, "/input/purpose".to_owned())
            }
            _ => (),
        }
    }
    if command == "approval correction" && parsed.value["correction"]["mode"] == "provenance" {
        invalid_field(&mut errors, "/correction/mode".to_owned());
    }
    if command == "POST /reports"
        && let Some(q) = parsed.value["filters"].get_mut("q")
        && let Some(text) = q.as_str()
    {
        if text.is_empty() {
            invalid_field(&mut errors, "/filters/q".to_owned());
        } else {
            *q = json!(text.to_ascii_lowercase());
        }
    }
    if command == "POST /transfers" {
        for (index, line) in parsed.value.array("lines").iter().enumerate() {
            if let (Some(from), Some(to)) = (line.opt_uuid("from"), line.opt_uuid("to"))
                && from == to
            {
                invalid_field(&mut errors, format!("/lines/{index}/to"));
            }
        }
    }
    if matches!(
        command,
        "POST /events/{E}/corrections" | "POST /custody-recoveries"
    ) && parsed.value.opt_text("replacesCorrectionId").is_some()
    {
        invalid_field(&mut errors, "/replacesCorrectionId".to_owned());
    }
    errors.sort_by(|(a, a_code), (b, b_code)| {
        pointer_order(&parsed.value, a, b).then_with(|| a_code.cmp(b_code))
    });
    if let Some((path, code)) = errors.into_iter().next() {
        return Err(Error::Wire(code, (!path.is_empty()).then_some(path)));
    }
    if let Some(lines) = parsed.value["lines"].as_array() {
        if lines
            .iter()
            .filter_map(|line| line["allocations"].as_array())
            .map(Vec::len)
            .sum::<usize>()
            > 5000
        {
            return Err(Error::code("LIMIT"));
        }
        if lines.is_empty() {
            return Err(Error::invalid("/lines"));
        }
    }
    Ok(parsed.value)
}

fn pointer_order(value: &Value, left: &str, right: &str) -> std::cmp::Ordering {
    let mut left = left.split('/').skip(1);
    let mut right = right.split('/').skip(1);
    let mut current = value;
    loop {
        let (a, b) = match (left.next(), right.next()) {
            (Some(a), Some(b)) => (a, b),
            (a, b) => return a.cmp(&b),
        };
        let order = match (a.parse::<usize>(), b.parse::<usize>()) {
            (Ok(a), Ok(b)) if current.is_array() => a.cmp(&b),
            _ => a.cmp(b),
        };
        if !order.is_eq() {
            return order;
        }
        current = if let Some(array) = current.as_array() {
            a.parse::<usize>()
                .ok()
                .and_then(|index| array.get(index))
                .unwrap_or(&Value::Null)
        } else {
            &current[a.replace("~1", "/").replace("~0", "~")]
        };
    }
}

pub fn request_digest(command: &str, target: &Value, input: &Value) -> String {
    digest(&canonical(&json!({
        "command": command, "contractVersion": 1, "input": input, "target": target
    })))
}

pub trait Input {
    fn text(&self, name: &str) -> &str;
    fn opt_text(&self, name: &str) -> Option<&str>;
    fn uuid(&self, name: &str) -> Uuid;
    fn opt_uuid(&self, name: &str) -> Option<Uuid>;
    fn number(&self, name: &str) -> Qty;
    fn integer(&self, name: &str) -> i64;
    fn event(&self, name: &str) -> i64;
    fn array(&self, name: &str) -> &[Value];
}

impl Input for Value {
    fn text(&self, name: &str) -> &str {
        self[name].as_str().expect("normalized text")
    }
    fn opt_text(&self, name: &str) -> Option<&str> {
        self[name].as_str()
    }
    fn uuid(&self, name: &str) -> Uuid {
        self.opt_uuid(name).expect("normalized UUID")
    }
    fn opt_uuid(&self, name: &str) -> Option<Uuid> {
        self.opt_text(name).and_then(id)
    }
    fn number(&self, name: &str) -> Qty {
        self.text(name).parse().expect("normalized quantity")
    }
    fn integer(&self, name: &str) -> i64 {
        self[name].as_i64().expect("normalized integer")
    }
    fn event(&self, name: &str) -> i64 {
        event_id(self.text(name)).expect("normalized event ID")
    }
    fn array(&self, name: &str) -> &[Value] {
        self[name].as_array().map(Vec::as_slice).unwrap_or_default()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn approval_correction_requires_signed_effects() {
        let input = json!({
            "id": "00000000-0000-4000-8000-000000000007",
            "command": "correction",
            "input": {
                "originalId": "9",
                "correction": {"mode": "provenance", "reason": "Synthetic note"}
            }
        });
        assert!(matches!(
            normalize("POST /approvals", Parsed { value: input }),
            Err(Error::Wire("INVALID_FIELD", Some(path))) if path == "/input/correction/mode"
        ));
    }

    #[test]
    fn request_goldens() {
        let path = std::env::var("KUFANG_CONTRACT_MD")
            .unwrap_or_else(|_| "../../docs/project/CONTRACTS.md".to_owned());
        let contract = std::fs::read_to_string(path).expect("read frozen contract");
        let mut checked = 0;
        for line in contract.lines() {
            let mut parts = line.splitn(3, '|');
            let (Some(golden), Some(status), Some(bytes)) =
                (parts.next(), parts.next(), parts.next())
            else {
                continue;
            };
            if golden.len() != 64 || status.parse::<u16>().is_err() {
                continue;
            }
            let request: Value = serde_json::from_str(bytes).unwrap();
            let command = request["command"].as_str().unwrap();
            let Some(command) = crate::http::MUTATIONS
                .iter()
                .chain([&"POST /uploads"])
                .find(|name| **name == command)
            else {
                continue;
            };
            let parsed = parse(&canonical(&request["input"])).unwrap();
            let normalized = normalize_nested(command, parsed, Some("receipt")).unwrap();
            assert_eq!(normalized, request["input"], "{command}");
            assert_eq!(
                request_digest(command, &request["target"], &normalized),
                golden,
                "{command}"
            );
            checked += 1;
        }
        assert_eq!(checked, 37);
        let current_revision = json!({
            "expectedRevision": 2,
            "roomId": "00000000-0000-4000-8000-000000000001",
            "targets": []
        });
        let normalized = normalize(
            "POST /openings/replace",
            parse(&canonical(&current_revision)).unwrap(),
        )
        .unwrap();
        assert_eq!(normalized, current_revision);
        assert_eq!(
            request_digest("POST /openings/replace", &json!({}), &normalized),
            "762e588e1b192895c39a8aad0a282632dc868a5d9c87d00eabba165fd4cef645"
        );
    }

    #[test]
    fn exact_dates_and_instants() {
        assert_eq!(date("0001-01-01").unwrap().to_string(), "0001-01-01");
        assert_eq!(date("2024-02-29").unwrap().to_string(), "2024-02-29");
        for invalid in ["2023-02-29", "0000-01-01", "2026-1-01", "10000-01-01"] {
            assert!(date(invalid).is_none(), "{invalid}");
        }
        for (local, utc) in [
            ("2026-11-01T01:30:00-04:00", "2026-11-01T05:30:00.000000Z"),
            ("2026-11-01T01:30:00-05:00", "2026-11-01T06:30:00.000000Z"),
            (
                "2026-01-01T00:00:00.000001+14:00",
                "2025-12-31T10:00:00.000001Z",
            ),
        ] {
            assert_eq!(timestamp(instant(local).unwrap()), utc);
        }
        for invalid in [
            "0001-01-01T00:00:00+00:01",
            "9999-12-31T23:59:59-00:01",
            "2026-10-15T16:00:00-00:00",
            "2026-10-15T16:00:00+14:01",
            "2026-10-15T16:00:60Z",
            "2026-10-15T16:00:00.0000001Z",
        ] {
            assert!(instant(invalid).is_none(), "{invalid}");
        }
    }

    #[test]
    fn literal_site_date_bounds() {
        for (raw, code) in [
            ("0001-01-01T04:56:02.000000Z", None),
            ("9999-12-31T23:59:59.999999Z", None),
            ("0001-01-01T04:56:01.999999Z", Some("INVALID_TIME")),
            ("0001-01-01T00:00:00-04:56", Some("INVALID_TIME")),
            ("0001-01-01T00:00:00+00:01", Some("INVALID_FIELD")),
        ] {
            let mut value = json!(raw);
            let mut errors = vec![];
            normalize_value(&mut value, Kind::Instant, "/effectiveAt", &mut errors).unwrap();
            assert_eq!(
                errors,
                code.map(|code| ("/effectiveAt".to_owned(), code))
                    .into_iter()
                    .collect::<Vec<_>>()
            );
        }
    }

    #[test]
    fn exact_decimal_syntax_and_scale() {
        for (raw, expected) in [
            (json!("2.010000000000"), "2.01"),
            (json!("-0.000"), "0"),
            (json!("999999999999999.999999"), "999999999999999.999999"),
        ] {
            let mut value = raw;
            let mut errors = vec![];
            normalize_value(&mut value, Kind::Qty, "", &mut errors).unwrap();
            assert!(errors.is_empty());
            assert_eq!(value, expected);
        }
        for raw in [
            json!("01"),
            json!("1e0"),
            json!(".5"),
            json!("0.0000001"),
            json!("1000000000000000"),
            json!(1.0),
            json!(1),
            json!(null),
        ] {
            let mut value = raw.clone();
            let mut errors = vec![];
            normalize_value(&mut value, Kind::Qty, "/qty", &mut errors).unwrap();
            assert_eq!(errors, [("/qty".to_owned(), "INVALID_FIELD")], "{raw}");
        }
    }
}
