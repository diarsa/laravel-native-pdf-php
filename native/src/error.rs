//! Error type shared by both rendering modes.
//!
//! Every failure maps to a stable machine-readable `code` and a process exit
//! status, so the PHP side can raise a specific, actionable exception instead
//! of parsing free-form text.

use std::fmt;

#[derive(Debug)]
pub enum ErrorKind {
    /// Bad command-line arguments or option values.
    Usage,
    /// Input exceeded `--max-input-bytes` (or a per-line cap in table mode).
    InputTooLarge,
    /// Input was not valid UTF-8, JSON or protocol data.
    InvalidInput,
    /// A configured limit (pages, output size, row height) was exceeded.
    LimitExceeded,
    /// A requested file is outside the allowed directories or unreadable.
    AssetDenied,
    /// The rendering engine failed.
    Render,
    /// Reading or writing files failed.
    Io,
    /// The wall-clock limit set with `--timeout-seconds` was reached.
    Timeout,
}

impl ErrorKind {
    pub fn code(&self) -> &'static str {
        match self {
            ErrorKind::Usage => "usage",
            ErrorKind::InputTooLarge => "input_too_large",
            ErrorKind::InvalidInput => "invalid_input",
            ErrorKind::LimitExceeded => "limit_exceeded",
            ErrorKind::AssetDenied => "asset_denied",
            ErrorKind::Render => "render_failed",
            ErrorKind::Io => "io",
            ErrorKind::Timeout => "timeout",
        }
    }

    pub fn exit_status(&self) -> i32 {
        match self {
            ErrorKind::Usage => 2,
            ErrorKind::InputTooLarge => 3,
            ErrorKind::InvalidInput => 4,
            ErrorKind::LimitExceeded => 5,
            ErrorKind::AssetDenied => 6,
            ErrorKind::Render => 7,
            ErrorKind::Io => 8,
            ErrorKind::Timeout => 9,
        }
    }
}

#[derive(Debug)]
pub struct Error {
    pub kind: ErrorKind,
    pub message: String,
}

impl Error {
    pub fn new(kind: ErrorKind, message: impl Into<String>) -> Self {
        Self {
            kind,
            message: message.into(),
        }
    }

    pub fn to_json(&self) -> String {
        serde_json::json!({
            "ok": false,
            "code": self.kind.code(),
            "message": self.message,
        })
        .to_string()
    }
}

impl fmt::Display for Error {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{}: {}", self.kind.code(), self.message)
    }
}

pub type Result<T> = std::result::Result<T, Error>;

pub fn usage(msg: impl Into<String>) -> Error {
    Error::new(ErrorKind::Usage, msg)
}
pub fn invalid(msg: impl Into<String>) -> Error {
    Error::new(ErrorKind::InvalidInput, msg)
}
pub fn limit(msg: impl Into<String>) -> Error {
    Error::new(ErrorKind::LimitExceeded, msg)
}
pub fn io(context: &str, e: std::io::Error) -> Error {
    Error::new(ErrorKind::Io, format!("{context}: {e}"))
}
