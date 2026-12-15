mod inspect;
mod validate;

use std::path::{Path, PathBuf};

use agenthub_doc_kit::{OutputFormat, excel, pdf};
use anyhow::{Context, Result};
use clap::{Parser, Subcommand};

const MAX_CONFIG_BYTES: u64 = 4 * 1024 * 1024;

#[derive(Parser)]
#[command(
    name = "agelto-estimates-kit",
    version,
    about = "Agelto estimate inspection, coordinate extraction, and deterministic validation toolkit"
)]
struct Cli {
    #[arg(long, global = true)]
    trace_id: Option<String>,
    #[command(subcommand)]
    command: Commands,
}

#[derive(Subcommand)]
enum Commands {
    /// Inspect document metadata, sheets/pages, text density and estimate cues
    Inspect { file: PathBuf },
    /// Dump visible (or specified) Excel/ODS sheets with sheet:S:row:R coordinates
    ExcelDump {
        file: PathBuf,
        #[arg(long)]
        sheet: Option<String>,
        #[arg(long)]
        include_hidden: bool,
        #[arg(long, default_value_t = 20000)]
        max_rows: usize,
        #[arg(long, value_enum, default_value_t = OutputFormat::Tsv)]
        format: OutputFormat,
    },
    /// Extract layout-preserving PDF text with page:P:line:L coordinates
    PdfExtract {
        file: PathBuf,
        /// Inclusive 1-based page range, e.g. "1..15" or "5"
        #[arg(long)]
        pages: Option<String>,
        #[arg(long, value_enum, default_value_t = OutputFormat::Tsv)]
        format: OutputFormat,
    },
    /// Build a compact UTF-8 reference bundle for AgentHub CLI agents
    PrepareReference {
        file: PathBuf,
        #[arg(long, default_value_t = 3_145_728)]
        max_bytes: usize,
        /// Total nonempty rows across visible sheets. Further rows are marked as omitted.
        #[arg(long, default_value_t = 20_000)]
        max_rows: usize,
        #[arg(long)]
        pages: Option<String>,
    },
    /// Validate canonical v2/v3 or Compact Wire JSON estimate output
    ValidateEstimate {
        file: Option<PathBuf>,
        /// Emit external_command ValidationDiagnostic[] JSON (reads stdin if file omitted)
        #[arg(long)]
        diagnostic_json: bool,
        /// Optional workspace path passed by AgentHub external validator
        #[arg(long)]
        workspace: Option<PathBuf>,
        /// Optional validator config JSON path passed by AgentHub
        #[arg(long)]
        config: Option<PathBuf>,
        /// Optional JSON schema path passed by AgentHub
        #[arg(long)]
        schema: Option<PathBuf>,
    },
}

fn main() -> Result<()> {
    let cli = Cli::parse();
    let trace_id = cli.trace_id.as_deref().map(validate_trace_id).transpose()?;
    let result = run(cli.command);
    match trace_id {
        Some(id) => result.with_context(|| format!("trace_id={id}")),
        None => result,
    }
}

fn validate_trace_id(raw: &str) -> Result<&str> {
    if raw.is_empty()
        || raw.len() > 128
        || !raw
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b':' | b'-'))
    {
        anyhow::bail!("invalid --trace-id: expected 1..128 chars matching [A-Za-z0-9._:-]");
    }
    Ok(raw)
}

fn run(command: Commands) -> Result<()> {
    match command {
        Commands::Inspect { file } => {
            let report = inspect::inspect_file(&file)?;
            println!("{}", serde_json::to_string_pretty(&report)?);
        }
        Commands::ExcelDump {
            file,
            sheet,
            include_hidden,
            max_rows,
            format,
        } => {
            let out = excel::dump_workbook(
                &file,
                sheet.as_deref(),
                include_hidden,
                &inspect::service_sheets(),
                max_rows,
                format,
            )?;
            print!("{out}");
        }
        Commands::PdfExtract {
            file,
            pages,
            format,
        } => {
            let range = pdf::parse_page_range(pages.as_deref())?;
            let out = pdf::extract_pdf(&file, range, format)?;
            print!("{out}");
        }
        Commands::PrepareReference {
            file,
            max_bytes,
            max_rows,
            pages,
        } => {
            let range = pdf::parse_page_range(pages.as_deref())?;
            let out = inspect::build_reference_bundle(&file, max_bytes, range, max_rows)?;
            print!("{out}");
        }
        Commands::ValidateEstimate {
            file,
            diagnostic_json,
            workspace: _workspace,
            config,
            schema: _schema,
        } => {
            let report = match file.as_deref() {
                Some(path) => validate::validate_file(path)?,
                None if diagnostic_json => validate::validate_stdin()?,
                None => anyhow::bail!("missing estimate JSON file path"),
            };

            if diagnostic_json {
                let strict = match config.as_deref() {
                    Some(path) => read_strict_config(path, MAX_CONFIG_BYTES)?,
                    None => false,
                };
                let diags = validate::to_diagnostics(&report, strict);
                let has_diags = !diags.is_empty();
                println!(
                    "{}",
                    serde_json::to_string(&diags)
                        .context("failed to serialize validation diagnostics")?
                );
                if has_diags {
                    std::process::exit(2);
                }
            } else {
                println!("{}", serde_json::to_string_pretty(&report)?);
                if !report.ok {
                    std::process::exit(2);
                }
            }
        }
    }

    Ok(())
}

fn read_strict_config(path: &Path, max_bytes: u64) -> Result<bool> {
    let file = std::fs::File::open(path)
        .with_context(|| format!("failed to read validator config {}", path.display()))?;
    let raw = validate::read_bounded_utf8(file, max_bytes)
        .with_context(|| format!("failed to read validator config {}", path.display()))?;
    let value: serde_json::Value = serde_json::from_str(&raw)
        .with_context(|| format!("invalid validator config JSON {}", path.display()))?;
    Ok(value
        .get("mode")
        .and_then(|m| m.as_str())
        .is_some_and(|m| m == "strict"))
}

#[cfg(test)]
mod tests {
    use super::*;

    struct TempFileGuard(PathBuf);

    impl TempFileGuard {
        fn new(name: &str, bytes: &[u8]) -> Self {
            let unique = format!(
                "agelto-estimates-kit-{}-{}-{name}",
                std::process::id(),
                std::time::SystemTime::now()
                    .duration_since(std::time::UNIX_EPOCH)
                    .map(|d| d.as_nanos())
                    .unwrap_or(0)
            );
            let path = std::env::temp_dir().join(unique);
            std::fs::write(&path, bytes).unwrap();
            Self(path)
        }
    }

    impl Drop for TempFileGuard {
        fn drop(&mut self) {
            let _ = std::fs::remove_file(&self.0);
        }
    }

    #[test]
    fn reference_limits_are_independent_and_default_to_twenty_thousand_rows() {
        for (extra, expected) in [(vec![], 20_000), (vec!["--max-rows", "17"], 17)] {
            let args = [
                "kit",
                "prepare-reference",
                "test.xlsx",
                "--max-bytes",
                "65536",
            ]
            .into_iter()
            .chain(extra);
            let Commands::PrepareReference {
                max_bytes,
                max_rows,
                ..
            } = Cli::parse_from(args).command
            else {
                panic!("unexpected command")
            };
            assert_eq!(max_rows, expected);
            assert_eq!(max_bytes, 65_536);
        }
    }

    #[test]
    fn read_strict_config_handles_utf8_bom_and_enforces_size_limit() {
        let strict_bom =
            TempFileGuard::new("strict-bom.json", b"\xEF\xBB\xBF{\"mode\":\"strict\"}");
        assert!(read_strict_config(&strict_bom.0, MAX_CONFIG_BYTES).unwrap());

        let lenient = TempFileGuard::new("lenient.json", b"{\"mode\":\"default\"}");
        assert!(!read_strict_config(&lenient.0, MAX_CONFIG_BYTES).unwrap());

        let oversized = TempFileGuard::new("oversized.json", b"{\"mode\":\"strict\"}");
        let err = read_strict_config(&oversized.0, 8).unwrap_err();
        assert!(format!("{err:#}").contains("exceeds maximum size"));
    }

    #[test]
    fn trace_id_global_flag_parses_at_end_for_subcommands_and_validates_format() {
        let trace = "0123456789abcdef0123456789abcdef";

        let inspect_cli = Cli::try_parse_from(["kit", "inspect", "doc.pdf", "--trace-id", trace])
            .expect("inspect accepts trailing --trace-id");
        assert_eq!(inspect_cli.trace_id.as_deref(), Some(trace));
        assert!(matches!(inspect_cli.command, Commands::Inspect { .. }));

        let ref_cli = Cli::try_parse_from([
            "kit",
            "prepare-reference",
            "doc.xlsx",
            "--max-bytes",
            "65536",
            "--trace-id",
            trace,
        ])
        .expect("prepare-reference accepts trailing --trace-id");
        assert_eq!(ref_cli.trace_id.as_deref(), Some(trace));
        assert!(matches!(
            ref_cli.command,
            Commands::PrepareReference {
                max_bytes: 65536,
                ..
            }
        ));

        let val_cli = Cli::try_parse_from([
            "kit",
            "validate-estimate",
            "estimate.json",
            "--trace-id",
            trace,
        ])
        .expect("validate-estimate accepts trailing --trace-id");
        assert_eq!(val_cli.trace_id.as_deref(), Some(trace));
        assert!(matches!(val_cli.command, Commands::ValidateEstimate { .. }));

        assert_eq!(validate_trace_id(trace).unwrap(), trace);
        assert_eq!(
            validate_trace_id("req_123:abc-1.0").unwrap(),
            "req_123:abc-1.0"
        );
        assert!(validate_trace_id("").is_err());
        assert!(validate_trace_id("bad\ntrace").is_err());
        assert!(validate_trace_id("bad trace").is_err());
        assert!(validate_trace_id(&"a".repeat(129)).is_err());
    }
}
