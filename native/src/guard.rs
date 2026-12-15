//! Process-level safety: OS resource limits, a wall-clock deadline, orphan
//! protection, and peak-memory reporting.
//!
//! These complement (never replace) container memory limits and the PHP-side
//! process timeout. `RLIMIT_AS` is only enforced on Linux; macOS ignores it,
//! which `doctor` reports.

use crate::error::{Error, ErrorKind, Result};
use std::time::Duration;

/// Apply address-space and CPU-time limits to the current process.
/// Returns human-readable warnings for limits the platform cannot enforce.
pub fn apply_rlimits(
    max_memory_mb: Option<u64>,
    max_cpu_seconds: Option<u64>,
) -> Result<Vec<String>> {
    let mut warnings = Vec::new();
    if let Some(mb) = max_memory_mb {
        if cfg!(target_os = "linux") {
            set_limit(libc::RLIMIT_AS as _, mb.saturating_mul(1024 * 1024))?;
        } else {
            warnings.push(format!(
                "--max-memory-mb={mb} is not enforced on this OS; use a container memory limit"
            ));
        }
    }
    if let Some(secs) = max_cpu_seconds {
        set_limit(libc::RLIMIT_CPU as _, secs)?;
    }
    Ok(warnings)
}

#[cfg(target_os = "linux")]
type Resource = libc::__rlimit_resource_t;
#[cfg(not(target_os = "linux"))]
type Resource = libc::c_int;

fn set_limit(resource: Resource, value: u64) -> Result<()> {
    let lim = libc::rlimit {
        rlim_cur: value as libc::rlim_t,
        rlim_max: value as libc::rlim_t,
    };
    // SAFETY: plain syscall with a valid, fully-initialised struct.
    let rc = unsafe { libc::setrlimit(resource, &lim) };
    if rc != 0 {
        return Err(Error::new(
            ErrorKind::Usage,
            format!("setrlimit failed: {}", std::io::Error::last_os_error()),
        ));
    }
    Ok(())
}

/// Exit if the parent process (the PHP worker) disappears, and enforce a
/// wall-clock deadline. Runs on a detached thread; costs one wakeup per 250ms.
pub fn start_watchdog(timeout: Option<Duration>) {
    #[cfg(target_os = "linux")]
    // SAFETY: prctl with PR_SET_PDEATHSIG only changes this process's own signal disposition.
    unsafe {
        libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL);
    }
    // SAFETY: getppid has no preconditions.
    let parent = unsafe { libc::getppid() };
    let started = std::time::Instant::now();
    std::thread::spawn(move || loop {
        std::thread::sleep(Duration::from_millis(250));
        // SAFETY: as above.
        if unsafe { libc::getppid() } != parent {
            // Parent died: we are orphaned. Nobody will read the result.
            std::process::exit(137);
        }
        if let Some(t) = timeout {
            if started.elapsed() >= t {
                let e = Error::new(
                    ErrorKind::Timeout,
                    format!("rendering exceeded --timeout-seconds={}", t.as_secs()),
                );
                eprintln!("{}", e.to_json());
                std::process::exit(e.kind.exit_status());
            }
        }
    });
}

/// Peak resident set size of this process in bytes.
pub fn peak_rss_bytes() -> u64 {
    // SAFETY: getrusage writes into a zeroed struct we own.
    let mut ru: libc::rusage = unsafe { std::mem::zeroed() };
    unsafe { libc::getrusage(libc::RUSAGE_SELF, &mut ru) };
    let v = ru.ru_maxrss as u64;
    if cfg!(target_os = "macos") {
        v
    } else {
        v * 1024
    }
}

/// Point fd 1 at /dev/null and return a handle to the original stdout.
///
/// Dependencies (blitz-html) print HTML parse diagnostics with `println!`;
/// silencing fd 1 keeps the machine-readable report the only thing the caller
/// reads. Called once at startup, before any rendering thread exists.
pub fn silence_stdout() -> Option<std::fs::File> {
    use std::os::fd::FromRawFd;
    // SAFETY: dup/open/dup2 on valid descriptors; ownership of the duplicate
    // is transferred to the returned File exactly once.
    unsafe {
        let saved = libc::dup(1);
        if saved < 0 {
            return None;
        }
        let null = libc::open(c"/dev/null".as_ptr(), libc::O_WRONLY);
        if null >= 0 {
            libc::dup2(null, 1);
            libc::close(null);
        }
        Some(std::fs::File::from_raw_fd(saved))
    }
}
