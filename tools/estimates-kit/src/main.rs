mod inspect;
mod validate;

use std::path::PathBuf;

use agenthub_doc_kit::{OutputFormat, excel, pdf};
use anyhow::{Context, Result};
use clap::{Parser, Subcommand};

#[derive(Parser)]
#[command(
    name = "agelto-estimates-kit",
    version,
    about = "Agelto estimate inspection, coordinate extraction, and deterministic validation toolkit"
)]
struct Cli {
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
    match cli.command {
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
                    Some(path) => {
                        let raw = std::fs::read_to_string(path).with_context(|| {
                            format!("failed to read validator config {}", path.display())
                        })?;
                        let value: serde_json::Value =
                            serde_json::from_str(&raw).with_context(|| {
                                format!("invalid validator config JSON {}", path.display())
                            })?;
                        value
                            .get("mode")
                            .and_then(|m| m.as_str())
                            .is_some_and(|m| m == "strict")
                    }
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
