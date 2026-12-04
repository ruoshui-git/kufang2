use std::io::ErrorKind;

use axum::{
    Json,
    http::StatusCode,
    response::{IntoResponse, Response},
};
use serde_json::json;

pub type Result<T> = std::result::Result<T, Error>;

#[derive(Debug)]
pub enum Error {
    Wire(&'static str, Option<String>),
    Database(sqlx::Error),
    Rediscover,
}

impl Error {
    pub fn code(code: &'static str) -> Self {
        Self::Wire(code, None)
    }

    pub fn at(code: &'static str, pointer: impl Into<String>) -> Self {
        let pointer = pointer.into();
        Self::Wire(code, (!pointer.is_empty()).then_some(pointer))
    }

    pub fn invalid(pointer: impl Into<String>) -> Self {
        Self::at("INVALID_FIELD", pointer)
    }

    pub fn retry(&self) -> bool {
        matches!(self, Self::Rediscover)
            || matches!(self.sqlstate().as_deref(), Some("40001" | "40P01"))
    }

    fn sqlstate(&self) -> Option<String> {
        match self {
            Self::Database(sqlx::Error::Database(error)) => {
                error.code().map(|code| code.into_owned())
            }
            _ => None,
        }
    }
}

impl From<sqlx::Error> for Error {
    fn from(error: sqlx::Error) -> Self {
        Self::Database(error)
    }
}

impl IntoResponse for Error {
    fn into_response(self) -> Response {
        let (code, pointer) = match self {
            Self::Wire(code, pointer) => (code, pointer),
            Self::Rediscover => ("RETRYABLE", None),
            Self::Database(ref error) => match self.sqlstate().as_deref() {
                Some(
                    "40001" | "40P01" | "55P03" | "57014" | "57P01" | "08003" | "08006" | "08007",
                ) => ("RETRYABLE", None),
                Some("23505" | "23P01") => ("IDENTITY_CONFLICT", None),
                // The client can replay the key when the connection could have
                // been lost during COMMIT.
                _ if matches!(error, sqlx::Error::Io(error) if matches!(
                    error.kind(),
                    ErrorKind::UnexpectedEof
                        | ErrorKind::ConnectionReset
                        | ErrorKind::ConnectionAborted
                        | ErrorKind::BrokenPipe
                )) =>
                {
                    ("RETRYABLE", None)
                }
                _ => {
                    eprintln!(
                        "Database operation failed ({:?}): {}",
                        self.sqlstate(),
                        error
                    );
                    ("INTERNAL", None)
                }
            },
        };
        let status = match code {
            "BAD_JSON" => 400,
            "UNAUTHENTICATED" => 401,
            "CSRF" | "FORBIDDEN" => 403,
            "NOT_FOUND" => 404,
            "LIMIT" => 413,
            "UNSUPPORTED_MEDIA" => 415,
            "INVALID_FIELD" | "INVALID_TIME" | "ALLOCATION_MISMATCH" | "UNREPRESENTABLE_QTY" => 422,
            "RETRYABLE" => 503,
            "INTERNAL" => 500,
            _ => 409,
        };
        (
            StatusCode::from_u16(status).expect("known status"),
            Json(json!({
                "error": { "code": code, "field": pointer }
            })),
        )
            .into_response()
    }
}
