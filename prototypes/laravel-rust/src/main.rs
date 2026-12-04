mod approvals;
mod auth;
mod catalog;
mod corrections;
mod db;
mod discovery;
mod drafts;
mod error;
mod http;
mod ledger;
mod media;
mod pages;
mod reads;
mod reports;
mod wire;
mod worker;
mod workflows;

use std::{env, io};

use laravel::http::middleware::{LimitBody, LimitUploads, SpoofMethods};

#[tokio::main]
async fn main() -> io::Result<()> {
    let config = |name| env::var(name).map_err(io::Error::other);
    let args: Vec<String> = env::args().skip(1).collect();
    if !args.is_empty() {
        return match args[0].as_str() {
            "worker-once" => worker::once(&args[1..])
                .await
                .map_err(|error| io::Error::other(format!("{error:?}"))),
            "password-reset" => auth::reset(&args[1..]).await.map_err(io::Error::other),
            _ => Err(io::Error::other("unknown command")),
        };
    }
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
    let pages_state = state.clone();
    let application = laravel::Application::configure()
        .with_middleware(move |middleware, _| {
            // The API applies the body limit with the contract's JSON error.
            middleware
                .append(LimitBody::none())
                .append(LimitUploads::none())
                .remove::<SpoofMethods>();
            middleware.web(|web| {
                use laravel::{
                    cookie::EncryptCookies, http::middleware::PreventRequestForgery,
                    session::StartSession,
                };
                web.remove::<EncryptCookies>()
                    .remove::<StartSession>()
                    .remove::<PreventRequestForgery>()
                    .append(pages::AuthorizedPages(pages_state))
                    .append(laravel::inertia::middleware(pages::Adapter));
            });
        })
        .with_routing(move |routing, _| {
            routing.routes(move |router| {
                http::routes(router, state);
                pages::assets(router);
            });
            routing.web(pages::routes);
        })
        .create();
    application
        .serve(env::var("KUFANG_BIND").unwrap_or_else(|_| "127.0.0.1:8320".to_owned()))
        .await
}
