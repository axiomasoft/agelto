mod excel;
mod inspect;
mod pdf;
mod validate;

use std::path::PathBuf;

use anyhow::Result;
use clap::{Parser, Subcommand, ValueEnum};

#[derive(Parser)]
#[command(
    name = "agelto-doc-kit",
    version,
    about = "Fast Rust document inspection, Excel/PDF extraction, and estimate validation toolkit"
)]
struct Cli {
    #[command(subcommand)]
    command: Commands,
}

#[derive(Copy, Clone, Debug, Eq, PartialEq, ValueEnum)]
pub enum OutputFormat {
    Tsv,
    Json,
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
        #[arg(long)]
        pages: Option<String>,
    },
    /// Validate canonical v2/v3 or Compact Wire JSON estimate output
    ValidateEstimate { file: PathBuf },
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
            let out =
                excel::dump_workbook(&file, sheet.as_deref(), include_hidden, max_rows, format)?;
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
            pages,
        } => {
            let range = pdf::parse_page_range(pages.as_deref())?;
            let out = inspect::build_reference_bundle(&file, max_bytes, range)?;
            print!("{out}");
        }
        Commands::ValidateEstimate { file } => {
            let report = validate::validate_file(&file)?;
            println!("{}", serde_json::to_string_pretty(&report)?);
            if !report.ok {
                std::process::exit(2);
            }
        }
    }

    Ok(())
}
