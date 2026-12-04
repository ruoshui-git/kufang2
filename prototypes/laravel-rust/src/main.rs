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
    let hooks = test_hooks(
        env::var("P3B_PROFILE").as_deref().unwrap_or("dev"),
        env::var_os("KUFANG_P3A_TEST_HOOKS").as_deref(),
    )?;
    let args: Vec<String> = env::args().skip(1).collect();
    if !args.is_empty() {
        return match args[0].as_str() {
            "worker-once" => worker::once(&args[1..], hooks)
                .await
                .map_err(|error| io::Error::other(format!("{error:?}"))),
            "password-reset" => auth::reset(&args[1..], hooks).await,
            "account-disable" => auth::set_enabled(&args[1..], false).await,
            "account-enable" => auth::set_enabled(&args[1..], true).await,
            _ => Err(io::Error::other("unknown command")),
        };
    }
    let url = config("KUFANG_DB_URL")?;
    let setting = match env::var("KUFANG_CURSOR_KEY_HEX") {
        Ok(key) => Some(key),
        Err(env::VarError::NotPresent) => None,
        Err(_) => return Err(io::Error::other("invalid cursor key encoding")),
    };
    let cursor_key = cursor_key(setting.as_deref(), hooks)?;
    let pool = db::pool(&url)
        .await
        .map_err(|err| io::Error::other(format!("database setup failed: {err:?}")))?;
    let state = http::State {
        pool,
        hooks,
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

fn cursor_key(setting: Option<&str>, hooks: bool) -> io::Result<[u8; 32]> {
    let mut key = [0; 32];
    if let Some(encoded) = setting {
        if encoded
            .bytes()
            .any(|b| !b.is_ascii_digit() && !(b'a'..=b'f').contains(&b))
        {
            return Err(io::Error::other("invalid cursor key encoding"));
        }
        hex::decode_to_slice(encoded, &mut key).map_err(io::Error::other)?;
        if !hooks && key == [0; 32] {
            return Err(io::Error::other("cursor fixture key requires test hooks"));
        }
    } else if !hooks {
        getrandom::fill(&mut key).map_err(|_| io::Error::other("could not generate cursor key"))?;
    }
    Ok(key)
}

fn test_hooks(profile: &str, setting: Option<&std::ffi::OsStr>) -> io::Result<bool> {
    match profile {
        "dev" => Ok(setting == Some(std::ffi::OsStr::new("1"))),
        "production-test" => Ok(true),
        "production" if setting.is_none() => Ok(false),
        "production" => Err(io::Error::other("production refuses KUFANG_P3A_TEST_HOOKS")),
        _ => Err(io::Error::other(
            "P3B_PROFILE must be dev, production-test or production",
        )),
    }
}

#[cfg(test)]
mod tests {
    use std::ffi::OsStr;

    use super::{cursor_key, test_hooks};

    #[test]
    fn cursor_fixture_key_requires_hooks() {
        let fixture = "00".repeat(32);
        assert_eq!(cursor_key(None, true).unwrap(), [0; 32]);
        assert_eq!(cursor_key(Some(&fixture), true).unwrap(), [0; 32]);
        assert!(cursor_key(Some(&fixture), false).is_err());
        assert!(cursor_key(Some("invalid"), false).is_err());
        assert_eq!(cursor_key(Some(&"01".repeat(32)), false).unwrap(), [1; 32]);
        assert_ne!(cursor_key(None, false).unwrap(), [0; 32]);
        assert_ne!(
            cursor_key(None, false).unwrap(),
            cursor_key(None, false).unwrap()
        );
    }

    #[test]
    fn production_rejects_any_presence_of_the_hook_setting() {
        assert!(!test_hooks("production", None).unwrap());
        for setting in ["", "0", "1"] {
            assert!(test_hooks("production", Some(OsStr::new(setting))).is_err());
        }
    }

    #[test]
    fn test_profiles_enable_hooks_as_configured() {
        assert!(!test_hooks("dev", None).unwrap());
        assert!(test_hooks("dev", Some(OsStr::new("1"))).unwrap());
        assert!(test_hooks("production-test", None).unwrap());
        assert!(test_hooks("unknown", None).is_err());
    }
}
