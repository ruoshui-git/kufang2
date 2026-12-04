mod catalog;
mod corrections;
mod db;
mod discovery;
mod error;
mod http;
mod ledger;
mod reads;
mod wire;
mod workflows;

use std::{env, io};

use laravel::http::middleware::{LimitBody, LimitUploads, SpoofMethods};

#[tokio::main]
async fn main() -> io::Result<()> {
    let config = |name| env::var(name).map_err(io::Error::other);
    let url = config("KUFANG_DB_URL")?;
    let cursor = config("KUFANG_CURSOR_KEY_HEX")?;
    let mut cursor_key = [0; 32];
    if cursor
        .bytes()
        .any(|b| !b.is_ascii_digit() && !(b'a'..=b'f').contains(&b))
    {
        return Err(io::Error::other("invalid cursor key encoding"));
    }
    hex::decode_to_slice(cursor, cursor_key.as_mut_slice()).map_err(io::Error::other)?;
    let pool = db::pool(&url)
        .await
        .map_err(|err| io::Error::other(format!("database setup failed: {err:?}")))?;
    let state = http::State {
        pool,
        hooks: env::var("KUFANG_P3A_TEST_HOOKS").as_deref() == Ok("1"),
        cursor_key,
    };
    let application = laravel::Application::configure()
        .with_middleware(|middleware, _| {
            // The API applies the body limit with the contract's JSON error.
            middleware
                .append(LimitBody::none())
                .append(LimitUploads::none())
                .remove::<SpoofMethods>();
        })
        .with_routing(move |routing, _| {
            routing.routes(move |router| http::routes(router, state.clone()));
        })
        .create();
    application
        .serve(env::var("KUFANG_BIND").unwrap_or_else(|_| "127.0.0.1:8320".to_owned()))
        .await
}
