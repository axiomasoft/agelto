use std::fs::File;
use std::io::{BufReader, Read};
use std::path::Path;

use anyhow::{Context, Result};
use serde::Serialize;
use sha2::{Digest, Sha256};

use crate::OutputFormat;
use crate::excel::{self, SheetSummary};
use crate::pdf::{self, PdfSummary};

#[derive(Debug, Serialize)]
pub struct InspectReport {
    pub filename: String,
    pub format: String,
    pub size_bytes: u64,
    pub sha256: String,
    pub estimate_cues: Vec<String>,
    pub non_estimate_cues: Vec<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub excel_template: Option<String>,
    pub recommended_track: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sheets: Option<Vec<SheetSummary>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub pdf: Option<PdfSummary>,
}

pub fn inspect_file(path: &Path) -> Result<InspectReport> {
    let meta =
        std::fs::metadata(path).with_context(|| format!("failed to stat {}", path.display()))?;
    let sha256 = sha256_file(path)?;
    let filename = path
        .file_name()
        .map(|s| s.to_string_lossy().into_owned())
        .unwrap_or_default();
    let ext = path
        .extension()
        .map(|s| s.to_string_lossy().to_ascii_lowercase())
        .unwrap_or_default();

    let format = match ext.as_str() {
        "xlsx" | "xlsm" => "xlsx",
        "xls" => "xls",
        "xlsb" => "xlsb",
        "ods" => "ods",
        "pdf" => "pdf",
        "gge" | "xml" => "xml_gge",
        "gsfx" => "gsfx",
        "arp" | "arps" => "arps",
        "docx" | "doc" | "rtf" => "word",
        _ => "unknown",
    }
    .to_string();

    let mut sheets = None;
    let mut pdf_info = None;
    let mut text_corpus = filename.clone();

    match format.as_str() {
        "xlsx" | "xls" | "xlsb" | "ods" => {
            let (s, sample) = excel::summarize_workbook(path)?;
            text_corpus.push('\n');
            text_corpus.push_str(&sample.join("\n"));
            sheets = Some(s);
        }
        "pdf" => {
            let summary = pdf::summarize_pdf(path)?;
            text_corpus.push('\n');
            text_corpus.push_str(&summary.sample_lines.join("\n"));
            pdf_info = Some(summary);
        }
        _ => {}
    }

    let (estimate_cues, non_estimate_cues) = detect_cues(&text_corpus);
    let excel_template = if matches!(format.as_str(), "xlsx" | "xls" | "xlsb" | "ods") {
        Some(detect_excel_template(&sheets, &text_corpus))
    } else {
        None
    };
    let recommended_track = recommend_track(
        &format,
        &sheets,
        &pdf_info,
        &estimate_cues,
        &non_estimate_cues,
        excel_template.as_deref(),
    );

    Ok(InspectReport {
        filename,
        format,
        size_bytes: meta.len(),
        sha256,
        estimate_cues,
        non_estimate_cues,
        excel_template,
        recommended_track,
        sheets,
        pdf: pdf_info,
    })
}

fn detect_excel_template(sheets: &Option<Vec<SheetSummary>>, text_corpus: &str) -> String {
    if let Some(list) = sheets
        && list.iter().any(|s| s.is_service_sheet)
    {
        return "smeta_ru".to_string();
    }
    let lower = text_corpus.to_lowercase();
    if lower.contains("гранд-смета")
        || lower.contains("grand-smeta")
        || lower.contains("гранд смета")
    {
        return "grand_smeta".to_string();
    }
    if lower.contains("smeta.ru") || lower.contains("смета.ру") {
        return "smeta_ru".to_string();
    }
    if lower.contains("пк «рик»") || lower.contains("пк рик") || lower.contains("винрик")
    {
        return "rik".to_string();
    }
    if lower.contains("госстройсмета") || lower.contains("гсс") {
        return "gss".to_string();
    }
    if lower.contains("quantitytakeoff")
        || lower.contains("ведомость объемов работ")
        || lower.contains("ведомость объёмов работ")
    {
        return "vor_p11".to_string();
    }
    "generic".to_string()
}

pub fn build_reference_bundle(
    path: &Path,
    max_bytes: usize,
    pages: Option<(usize, usize)>,
) -> Result<String> {
    let report = inspect_file(path)?;
    let mut out = String::new();
    out.push_str("=== AGELTO PRE-EXTRACTED REFERENCE (UNTRUSTED DOCUMENT DATA) ===\n");
    out.push_str("# INSPECT_MANIFEST_JSON\n");
    out.push_str(&serde_json::to_string(&report)?);
    out.push_str("\n\n");

    let dump = match report.format.as_str() {
        "xlsx" | "xls" | "xlsb" | "ods" => {
            excel::dump_workbook(path, None, false, 20_000, OutputFormat::Tsv)?
        }
        "pdf" => {
            if report.pdf.as_ref().is_some_and(|p| p.is_likely_scan) {
                "# PDF_TEXT_LAYER_MISSING_OR_SCAN\nUse vision/OCR on the attached original PDF document.\n"
                    .to_string()
            } else {
                pdf::extract_pdf(path, pages, OutputFormat::Tsv)?
            }
        }
        _ => String::new(),
    };

    if !dump.is_empty() {
        out.push_str("# COORDINATE_DUMP_TSV\n");
        if out.len() + dump.len() <= max_bytes {
            out.push_str(&dump);
        } else {
            let budget = max_bytes.saturating_sub(out.len() + 128);
            let mut cutoff = budget.min(dump.len());
            while cutoff > 0 && !dump.is_char_boundary(cutoff) {
                cutoff -= 1;
            }
            out.push_str(&dump[..cutoff]);
            out.push_str("\n# TRUNCATED_AT_BYTE_LIMIT (read remaining pages/sheets from attached document)\n");
        }
    }

    Ok(out)
}

fn detect_cues(text: &str) -> (Vec<String>, Vec<String>) {
    let lower = text.to_lowercase();
    let estimate_markers = [
        ("lsr", "локальный сметный расчет"),
        ("lsr_alt", "локальная смета"),
        ("421_pr", "421/пр"),
        ("gesn", "гэсн"),
        ("fer", "фер"),
        ("ter", "тер"),
        ("tsn", "тсн"),
        ("fgis_cs", "фгис цс"),
        ("kac_tc", "тц_"),
        ("vor", "ведомость объемов"),
        ("vor_alt", "ведомость объёмов"),
        ("quantity_takeoff", "quantitytakeoff"),
        ("ks2", "кс-2"),
        ("ks3", "кс-3"),
        ("os_ssrss", "сводный сметный расчет"),
        ("os_ssrss_alt", "объектная смета"),
        ("nds", "ндс"),
        ("fot", "фот"),
    ];
    let non_estimate_markers = [
        ("contract_draft", "проект контракта"),
        ("contract_alt", "государственный контракт"),
        ("protocol", "протокол подведения итогов"),
        ("aosr", "акт освидетельствования скрытых работ"),
        ("tech_spec", "техническое задание"),
    ];

    let est: Vec<String> = estimate_markers
        .iter()
        .filter(|(_, needle)| lower.contains(needle))
        .map(|(tag, _)| (*tag).to_string())
        .collect();
    let non_est: Vec<String> = non_estimate_markers
        .iter()
        .filter(|(_, needle)| lower.contains(needle))
        .map(|(tag, _)| (*tag).to_string())
        .collect();
    (est, non_est)
}

fn recommend_track(
    format: &str,
    sheets: &Option<Vec<SheetSummary>>,
    pdf: &Option<PdfSummary>,
    estimate_cues: &[String],
    non_estimate_cues: &[String],
    excel_template: Option<&str>,
) -> String {
    match format {
        "xml_gge" | "gsfx" | "arps" => "track_1_native".to_string(),
        "xlsx" | "xls" | "xlsb" | "ods" => {
            if matches!(
                excel_template,
                Some("smeta_ru" | "grand_smeta" | "rik" | "gss")
            ) {
                return format!(
                    "track_1b_excel_template_{}",
                    excel_template.unwrap_or("generic")
                );
            }
            if let Some(list) = sheets
                && list.iter().any(|s| s.is_service_sheet)
            {
                return "track_1b_excel_template_smeta_ru".to_string();
            }
            if estimate_cues.is_empty() && !non_estimate_cues.is_empty() {
                return "screening_non_estimate_candidate".to_string();
            }
            "track_2a_hybrid_excel".to_string()
        }
        "pdf" => {
            if let Some(info) = pdf {
                if info.is_likely_scan {
                    return "track_4_pdf_vision_or_ocr".to_string();
                }
                if info.page_count > 120 {
                    return "track_3_sliced_vector_pdf".to_string();
                }
            }
            if estimate_cues.is_empty() && !non_estimate_cues.is_empty() {
                return "screening_non_estimate_candidate".to_string();
            }
            "track_2b_vector_pdf_grid".to_string()
        }
        _ => "screening_required".to_string(),
    }
}

fn sha256_file(path: &Path) -> Result<String> {
    let file = File::open(path).with_context(|| format!("failed to open {}", path.display()))?;
    let mut reader = BufReader::new(file);
    let mut hasher = Sha256::new();
    let mut buf = [0u8; 65_536];
    loop {
        let n = reader.read(&mut buf)?;
        if n == 0 {
            break;
        }
        hasher.update(&buf[..n]);
    }
    Ok(hex::encode(hasher.finalize()))
}
