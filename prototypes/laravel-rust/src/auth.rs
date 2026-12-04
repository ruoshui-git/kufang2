use std::{
    env, io,
    net::{IpAddr, SocketAddr},
    sync::OnceLock,
};

use argon2::{
    Algorithm, Argon2, Params, PasswordHash, PasswordHasher, PasswordVerifier, Version,
    password_hash::SaltString,
};
use axum::{
    extract::{ConnectInfo, Request},
    http::{HeaderMap, HeaderValue, header},
    response::{IntoResponse, Response},
};
use base64::{Engine as _, engine::general_purpose::URL_SAFE_NO_PAD};
use chrono::{Duration, Timelike};
use serde_json::json;
use sqlx::{Connection, PgConnection};
use uuid::Uuid;
use zeroize::Zeroizing;

use crate::{
    db::{self, Credentials, Hooks},
    error::{Error, Result},
    http::{self, State},
    wire,
};

const COOKIE_SCOPE: &str = "Path=/; Secure; HttpOnly; SameSite=Lax";

fn random<const N: usize>() -> Result<[u8; N]> {
    let mut bytes = [0; N];
    getrandom::fill(&mut bytes).map_err(|_| Error::code("INTERNAL"))?;
    Ok(bytes)
}

fn hash_password(password: &str) -> Result<String> {
    let config = Params::new(19 * 1024, 2, 1, None).expect("fixed Argon2id parameters");
    let salt = SaltString::encode_b64(&random::<16>()?).expect("16-byte salt");
    Argon2::new(Algorithm::Argon2id, Version::V0x13, config)
        .hash_password(password.as_bytes(), &salt)
        .map(|hash| hash.to_string())
        .map_err(|_| Error::code("INTERNAL"))
}

fn verify_password(stored: Option<String>, password: &str) -> Result<bool> {
    static DUMMY: OnceLock<String> = OnceLock::new();
    // This fixed PHC value is a public synthetically generated dummy, never a credential.
    let dummy = DUMMY.get_or_init(|| hash_password("prototype unknown login").expect("dummy hash"));
    let parsed = stored
        .as_deref()
        .and_then(|phc| PasswordHash::new(phc).ok());
    let hash = parsed
        .clone()
        .unwrap_or_else(|| PasswordHash::new(dummy).expect("dummy PHC"));
    let verified = Argon2::default()
        .verify_password(password.as_bytes(), &hash)
        .is_ok();
    Ok(parsed.is_some() && verified)
}

fn source_bucket(address: IpAddr) -> String {
    match address {
        IpAddr::V4(ip) => {
            let [a, b, c, _] = ip.octets();
            format!("source:{a}.{b}.{c}.0/24")
        }
        IpAddr::V6(ip) => {
            if let Some(ip) = ip.to_ipv4_mapped() {
                return source_bucket(ip.into());
            }
            let [a, b, c, d, ..] = ip.segments();
            format!("source:{a:x}:{b:x}:{c:x}:{d:x}::/64")
        }
    }
}

fn login_source(headers: &HeaderMap, hooks: bool, peer: Option<IpAddr>) -> Option<IpAddr> {
    if hooks
        && let Some(address) = headers
            .get("X-P3A-Source-IP")
            .and_then(|value| value.to_str().ok())
            .and_then(|text| text.parse().ok())
    {
        return Some(address);
    }
    peer
}

fn with_cookie(mut response: Response, value: String) -> Response {
    response.headers_mut().insert(
        header::SET_COOKIE,
        HeaderValue::from_str(&value).expect("safe cookie"),
    );
    response
}

#[derive(sqlx::FromRow)]
struct LoginAccount {
    id: Uuid,
    enabled: bool,
    auth_rev: i64,
    password_hash: String,
}

pub async fn login(state: &State, request: Request) -> Result<Response> {
    let (parts, body) = request.into_parts();
    http::json_transport(&parts.headers)?;
    let parsed = wire::parse(&http::read_body(body).await?)?;
    let origin = env::var("KUFANG_PUBLIC_ORIGIN").unwrap_or_default();
    if origin.is_empty()
        || parts.headers.get_all(header::ORIGIN).iter().count() != 1
        || parts
            .headers
            .get(header::ORIGIN)
            .and_then(|v| v.to_str().ok())
            != Some(origin.as_str())
    {
        return Err(Error::code("CSRF"));
    }
    let mut values = match parsed.value {
        serde_json::Value::Object(values) => values,
        _ => return Err(Error::invalid("")),
    };
    if let Some(field) = values
        .keys()
        .find(|name| !matches!(name.as_str(), "login" | "password"))
    {
        return Err(Error::invalid(wire::pointer("", field)));
    }
    let login = values
        .remove("login")
        .and_then(|x| x.as_str().map(str::to_ascii_lowercase))
        .filter(|value| !value.is_empty() && !value.contains('\0'))
        .ok_or_else(|| Error::invalid("/login"))?;
    let password = Zeroizing::new(
        values
            .remove("password")
            .and_then(|x| x.as_str().map(str::to_owned))
            .filter(|value| !value.contains('\0'))
            .ok_or_else(|| Error::invalid("/password"))?,
    );
    let hooks = Hooks::parse(&parts.headers, state.hooks)?;
    let prior = Credentials::extract(&parts.headers).ok();
    let mut tx = state.pool.begin().await?;
    let tentative: Option<Uuid> = sqlx::query_scalar("SELECT id FROM account WHERE login=$1")
        .bind(&login)
        .fetch_optional(&mut *tx)
        .await?;
    let prior_account = if let Some(prior) = &prior {
        db::session_account(&mut tx, &prior.session).await?
    } else {
        None
    };
    hooks.gate(&mut tx, 5).await?;
    db::lock_accounts(
        &mut tx,
        tentative
            .into_iter()
            .chain(prior_account)
            .map(|id| (id, true)),
    )
    .await?;
    if let Some(prior) = &prior {
        db::lock_session(&mut tx, &prior.session, true).await?;
    }
    let name_bucket = format!("login:{}", wire::digest(login.as_bytes()));
    let mut buckets = vec![name_bucket];
    let peer = parts
        .extensions
        .get::<ConnectInfo<SocketAddr>>()
        .map(|ConnectInfo(address)| address.ip());
    if let Some(address) = login_source(&parts.headers, state.hooks, peer) {
        buckets.push(source_bucket(address));
    }
    buckets.sort();
    for bucket in &buckets {
        db::advisory(&mut tx, "login-rate", bucket, true).await?;
    }
    let now = hooks.now();
    let minute = now
        .with_second(0)
        .and_then(|time| time.with_nanosecond(0))
        .expect("UTC minute");
    let throttled: bool = sqlx::query_scalar(
        "SELECT EXISTS(SELECT 1 FROM auth_limit WHERE bucket=ANY($1) AND window_started=$2 AND attempts>=10)",
    ).bind(&buckets).bind(minute).fetch_one(&mut *tx).await?;
    if throttled {
        let seconds = ((minute + Duration::minutes(1) - now)
            .num_microseconds()
            .unwrap()
            + 999_999)
            / 1_000_000;
        let mut response = Error::code("THROTTLED").into_response();
        response
            .headers_mut()
            .insert(header::RETRY_AFTER, HeaderValue::from(seconds));
        return Ok(response);
    }
    let account: Option<LoginAccount> = sqlx::query_as(
        "SELECT id,enabled,auth_rev,password_hash FROM account WHERE login=$1 AND id=$2",
    )
    .bind(&login)
    .bind(tentative)
    .fetch_optional(&mut *tx)
    .await?;
    let stored = account.as_ref().map(|row| row.password_hash.clone());
    let valid = tokio::task::spawn_blocking(move || verify_password(stored, &password))
        .await
        .map_err(|_| Error::code("INTERNAL"))??;
    let Some(account) = account.filter(|row| row.enabled && valid) else {
        for bucket in buckets {
            sqlx::query("INSERT INTO auth_limit(bucket,attempts,window_started) VALUES ($1,1,$2)
                ON CONFLICT(bucket) DO UPDATE SET attempts=CASE WHEN auth_limit.window_started=EXCLUDED.window_started
                THEN auth_limit.attempts+1 ELSE 1 END,window_started=EXCLUDED.window_started")
                .bind(bucket).bind(minute).execute(&mut *tx).await?;
        }
        tx.commit().await?;
        return Err(Error::code("UNAUTHENTICATED"));
    };
    let raw_session = random::<32>()?;
    let raw_csrf = random::<32>()?;
    let expires = now + Duration::hours(8);
    if let Some(prior) = prior {
        sqlx::query("DELETE FROM auth_session WHERE token_digest=$1")
            .bind(prior.session)
            .execute(&mut *tx)
            .await?;
    }
    sqlx::query("INSERT INTO auth_session(token_digest,account_id,auth_rev,csrf_digest,expires_at) VALUES ($1,$2,$3,$4,$5)")
        .bind(wire::digest(&raw_session)).bind(account.id).bind(account.auth_rev)
        .bind(wire::digest(&raw_csrf)).bind(expires).execute(&mut *tx).await?;
    tx.commit().await?;
    let value = json!({"data":{"accountId":account.id,"csrfToken":URL_SAFE_NO_PAD.encode(raw_csrf),"expiresAt":wire::timestamp(expires)}});
    Ok(with_cookie(
        http::response(200, value, false),
        format!(
            "kufang_session={}; {COOKIE_SCOPE}; Max-Age=28800",
            URL_SAFE_NO_PAD.encode(raw_session)
        ),
    ))
}

pub fn session_data(principal: &db::Principal) -> serde_json::Value {
    json!({"accountId":principal.id,"expiresAt":wire::timestamp(principal.expires)})
}

pub async fn logout(state: &State, request: Request) -> Result<Response> {
    let credentials = Credentials::extract(request.headers())?;
    let hooks = Hooks::parse(request.headers(), state.hooks)?;
    let mut tx = state.pool.begin().await?;
    let id = db::session_account(&mut tx, &credentials.session)
        .await?
        .ok_or_else(|| Error::code("UNAUTHENTICATED"))?;
    hooks.gate(&mut tx, 5).await?;
    db::lock_accounts(&mut tx, [(id, true)]).await?;
    db::lock_session(&mut tx, &credentials.session, true).await?;
    db::verify_session(&mut tx, &credentials, hooks.now(), id, true).await?;
    sqlx::query("DELETE FROM auth_session WHERE token_digest=$1")
        .bind(&credentials.session)
        .execute(&mut *tx)
        .await?;
    hooks.before_commit(&mut tx, 0).await?;
    tx.commit().await?;
    hooks.after_commit(&state.pool).await?;
    Ok(with_cookie(
        http::response(200, json!({"data":{"signedOut":true}}), false),
        format!("kufang_session=; {COOKIE_SCOPE}; Max-Age=0"),
    ))
}

fn operator_args<'a>(args: &'a [String], command: &str) -> io::Result<(Uuid, &'a str)> {
    let [account_flag, account, reason_flag, reason] = args else {
        return Err(io::Error::other(format!(
            "usage: {command} --account <ID> --reason <text>"
        )));
    };
    if account_flag != "--account"
        || reason_flag != "--reason"
        || reason.trim().is_empty()
        || reason.contains('\0')
    {
        return Err(io::Error::other(
            "expected a valid --account and nonempty --reason",
        ));
    }
    let account = wire::id(account).ok_or_else(|| io::Error::other("invalid account ID"))?;
    Ok((account, reason))
}

pub async fn reset(args: &[String], hooks: bool) -> io::Result<()> {
    let (account, reason) = operator_args(args, "password-reset")?;
    let password = Zeroizing::new(rpassword::prompt_password("New password: ")?);
    let confirm = Zeroizing::new(rpassword::prompt_password("Repeat password: ")?);
    if password.as_str() != confirm.as_str() || !(12..=128).contains(&password.chars().count()) {
        return Err(io::Error::other(
            "passwords must match and contain 12 to 128 Unicode scalar values",
        ));
    }
    let hash = hash_password(&password).map_err(|_| io::Error::other("password hash failed"))?;
    let gate = db::env_gate(hooks, "P3B_RESET_GATE_BEFORE_COMMIT")
        .map_err(|_| io::Error::other("invalid reset checkpoint"))?;
    let mut conn = operator_connection().await?;
    change_account(
        &mut conn,
        account,
        reason,
        AccountChange::Password(hash),
        gate,
    )
    .await
}

pub async fn set_enabled(args: &[String], enabled: bool) -> io::Result<()> {
    let command = if enabled {
        "account-enable"
    } else {
        "account-disable"
    };
    let (account, reason) = operator_args(args, command)?;
    let mut conn = operator_connection().await?;
    change_account(
        &mut conn,
        account,
        reason,
        AccountChange::Enabled(enabled),
        None,
    )
    .await
}

async fn operator_connection() -> io::Result<PgConnection> {
    let url = env::var("KUFANG_OPERATOR_URL").map_err(io::Error::other)?;
    PgConnection::connect(&url).await.map_err(io::Error::other)
}

enum AccountChange {
    Password(String),
    Enabled(bool),
}

async fn change_account(
    conn: &mut PgConnection,
    account: Uuid,
    reason: &str,
    change: AccountChange,
    gate: Option<i32>,
) -> io::Result<()> {
    let mut tx = conn.begin().await.map_err(io::Error::other)?;
    db::lock_accounts(&mut tx, [(account, true)])
        .await
        .map_err(|error| io::Error::other(format!("{error:?}")))?;
    let revoke = !matches!(change, AccountChange::Enabled(true));
    if revoke {
        sqlx::query("SELECT token_digest FROM kufang.auth_session WHERE account_id=$1 ORDER BY token_digest FOR UPDATE")
            .bind(account).execute(&mut *tx).await.map_err(io::Error::other)?;
    }
    let (result, action) = match change {
        AccountChange::Password(hash) => (
            sqlx::query(
                "UPDATE kufang.account SET password_hash=$1,auth_rev=auth_rev+1 WHERE id=$2",
            )
            .bind(hash)
            .bind(account)
            .execute(&mut *tx)
            .await,
            "password_reset",
        ),
        AccountChange::Enabled(enabled) => (
            sqlx::query("UPDATE kufang.account SET enabled=$1,auth_rev=auth_rev+1 WHERE id=$2")
                .bind(enabled)
                .bind(account)
                .execute(&mut *tx)
                .await,
            if enabled {
                "account_enable"
            } else {
                "account_disable"
            },
        ),
    };
    if result.map_err(io::Error::other)?.rows_affected() != 1 {
        return Err(io::Error::other("account not found"));
    }
    if revoke {
        sqlx::query("DELETE FROM kufang.auth_session WHERE account_id=$1")
            .bind(account)
            .execute(&mut *tx)
            .await
            .map_err(io::Error::other)?;
    }
    sqlx::query("INSERT INTO kufang.audit(actor_id,at,object_type,object_key,action,evidence)
        VALUES (NULL,statement_timestamp(),'account',($1::uuid)::text,$3,jsonb_build_object('operator',session_user,'accountId',$1::uuid,'reason',$2::text))")
        .bind(account).bind(reason).bind(action).execute(&mut *tx).await.map_err(io::Error::other)?;
    if let Some(key) = gate {
        db::test_gate(&mut tx, key)
            .await
            .map_err(|error| io::Error::other(format!("{error:?}")))?;
    }
    tx.commit().await.map_err(io::Error::other)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn source_buckets_use_the_trusted_peer_network() {
        let bucket = |address: &str| source_bucket(address.parse().unwrap());
        assert_eq!(bucket("192.0.2.4"), bucket("192.0.2.249"));
        assert_eq!(bucket("::ffff:192.0.2.4"), bucket("192.0.2.4"));
        assert_ne!(bucket("192.0.2.4"), bucket("192.0.3.4"));
        assert_eq!(bucket("2001:db8:1:2::3"), bucket("2001:db8:1:2::4"));
        assert_ne!(bucket("2001:db8:1:2::3"), bucket("2001:db8:1:3::3"));
    }
}
