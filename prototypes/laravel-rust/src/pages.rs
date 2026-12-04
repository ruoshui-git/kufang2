use std::{env, path::PathBuf};

use axum::{
    extract::Request,
    http::{HeaderValue, header},
    response::{IntoResponse as _, Response},
};
use laravel::{
    http::{Middleware, Next},
    inertia::{self, RootPage, props},
    routing::Router,
    view::Html,
};
use serde_json::Value;

use crate::{
    auth,
    db::{self, Acl, Credentials, Hooks},
    error::{Error, Result},
    http::{self, State},
};

#[derive(Clone)]
struct PageRoute {
    component: &'static str,
    api: &'static str,
}

impl PageRoute {
    fn find(path: &str) -> Option<Self> {
        let (component, api) = match path
            .trim_start_matches('/')
            .split('/')
            .collect::<Vec<_>>()
            .as_slice()
        {
            ["login"] => ("Login", "/session"),
            ["holdings"] => ("Holdings", "/holdings"),
            ["drafts", _] => ("DraftReview", "/drafts/{id}"),
            ["loans", _, "settle"] => ("LoanSettlement", "/loans/{E}"),
            ["counts", _] => ("CountReview", "/counts/{id}"),
            ["events", _, "print"] => ("PrintableRecord", "/events/{E}"),
            ["reports", _] => ("Report", "/reports/{id}"),
            _ => return None,
        };
        Some(Self { component, api })
    }
}

#[derive(Clone)]
struct PageData {
    component: &'static str,
    session: Value,
    data: Value,
}

pub struct AuthorizedPages(pub State);

impl Middleware for AuthorizedPages {
    async fn handle(
        &self,
        mut request: laravel::http::Request,
        next: Next,
    ) -> laravel::Result<laravel::http::Response> {
        let path = request.uri().path();
        if let Some(route) = PageRoute::find(path) {
            // The adapter may respond to an old asset version before calling the handler.
            // Resolve every protected target before giving it the request.
            let data = prepare(
                &self.0,
                route,
                path,
                request.uri().query(),
                request.headers(),
            )
            .await;
            match data {
                Ok(data) => {
                    request.extensions_mut().insert(data);
                }
                Err(error) => {
                    let denied = if matches!(error, Error::Wire("UNAUTHENTICATED", _)) {
                        let inertia = request
                            .headers()
                            .get("X-Inertia")
                            .is_some_and(|value| value == "true");
                        let (status, name) = if inertia {
                            (
                                axum::http::StatusCode::CONFLICT,
                                axum::http::HeaderName::from_static("x-inertia-location"),
                            )
                        } else {
                            (axum::http::StatusCode::FOUND, header::LOCATION)
                        };
                        (status, [(name, "/login")]).into_response()
                    } else {
                        error.into_response()
                    };
                    let mut denied = http::respond(Ok(denied));
                    denied
                        .headers_mut()
                        .append(header::VARY, HeaderValue::from_static("X-Inertia"));
                    return Ok(laravel::http::Response::from_http(denied));
                }
            }
        }
        let mut response = next.run(request).await;
        response.headers_mut().insert(
            header::CACHE_CONTROL,
            HeaderValue::from_static("private, no-store"),
        );
        Ok(response)
    }
}

async fn prepare(
    state: &State,
    route: PageRoute,
    path: &str,
    query: Option<&str>,
    headers: &axum::http::HeaderMap,
) -> Result<PageData> {
    let mut tx = state.pool.begin().await?;
    sqlx::query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY")
        .execute(&mut *tx)
        .await?;
    let hooks = Hooks::parse(headers, state.hooks)?;
    let now = hooks.now();
    let principal = match Credentials::extract(headers) {
        Ok(credentials) => db::authenticate(&mut tx, &credentials, now, false, None).await,
        Err(error) => Err(error),
    };
    let (session, data) = match principal {
        Ok(actor) if route.component == "Login" => (auth::session_data(&actor), Value::Null),
        Ok(actor) => {
            let acl = Acl::load(&mut tx, actor.id).await?;
            hooks.read_snapshot(&mut tx).await?;
            let data =
                http::read_data(&mut tx, state, &acl, &actor, now, route.api, path, query).await?;
            (auth::session_data(&actor), data)
        }
        Err(Error::Wire("UNAUTHENTICATED", _)) if route.component == "Login" => {
            (Value::Null, Value::Null)
        }
        Err(error) => return Err(error),
    };
    tx.commit().await?;
    Ok(PageData {
        component: route.component,
        session,
        data,
    })
}

pub struct Adapter;
impl inertia::Middleware for Adapter {
    fn version(&self) -> Option<String> {
        Some(
            std::fs::read_to_string(dist().join("version.txt"))
                .ok()
                .map(|text| text.trim().to_owned())
                .filter(|text| !text.is_empty())
                .unwrap_or_else(|| "p3b-dev".to_owned()),
        )
    }

    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        // The shared v2 client reads the data-page attribute. The framework
        // adapter's default root uses the v3 script element instead.
        let attribute = serde_json::to_string(page.page())
            .expect("serializable Inertia page")
            .replace('&', "&amp;")
            .replace('"', "&quot;")
            .replace('\'', "&#39;")
            .replace('<', "&lt;")
            .replace('>', "&gt;");
        Ok(Html::raw(format!(
            r#"<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Kufang</title><link rel="stylesheet" href="/build/p3b.css">
<script type="module" src="/build/p3b.js"></script>{}</head><body><div id="app" data-page="{attribute}"></div></body></html>"#,
            page.head()
        )))
    }
}

pub fn routes(router: &mut Router) {
    for path in [
        "/login",
        "/holdings",
        "/drafts/{id}",
        "/loans/{E}/settle",
        "/counts/{id}",
        "/events/{E}/print",
        "/reports/{id}",
    ] {
        router.get(path, render);
    }
}

async fn render(request: Request) -> Response {
    let Some(page) = request.extensions().get::<PageData>() else {
        return http::respond(Err(Error::code("NOT_FOUND")));
    };
    let result = inertia::render(
        page.component,
        props! { session => &page.session, data => &page.data },
    );
    let result = if page.component == "Login" {
        result.clear_history()
    } else {
        result.encrypt_history(true)
    };
    laravel::http::IntoResponse::into_response(result).into_http()
}

fn dist() -> PathBuf {
    env::var_os("KUFANG_CLIENT_DIST")
        .map(PathBuf::from)
        .unwrap_or_else(|| "/client".into())
}

pub fn assets(router: &mut Router) {
    for (path, name, content_type) in [
        ("/build/p3b.js", "p3b.js", "text/javascript; charset=utf-8"),
        ("/build/p3b.css", "p3b.css", "text/css; charset=utf-8"),
    ] {
        router.get(path, move || async move {
            match tokio::fs::read(dist().join(name)).await {
                Ok(bytes) => (
                    [
                        (header::CONTENT_TYPE, content_type),
                        (header::CACHE_CONTROL, "no-cache"),
                    ],
                    bytes,
                )
                    .into_response(),
                Err(_) => Error::code("NOT_FOUND").into_response(),
            }
        });
    }
}
