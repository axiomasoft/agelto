use std::path::Path;

use agenthub_doc_kit::{
    excel::SheetSummary, inspect as generic_inspect, pdf::PdfSummary, reference,
};
use anyhow::Result;
use serde::Serialize;

const SERVICE_SHEETS: &[&str] = &[
    "настройки",
    "параметры",
    "константы",
    "служебный",
    "settings",
    "config",
];

pub(crate) fn service_sheets() -> Vec<String> {
    SERVICE_SHEETS.iter().map(|s| (*s).to_string()).collect()
}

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
    let base = generic_inspect::inspect_file(path, &service_sheets())?;
    let ext = path
        .extension()
        .map(|s| s.to_string_lossy().to_ascii_lowercase())
        .unwrap_or_default();

    let format = match ext.as_str() {
        "gge" | "xml" => "xml_gge".to_string(),
        "gsfx" => "gsfx".to_string(),
        "arp" | "arps" => "arps".to_string(),
        "docx" | "doc" | "rtf" => "word".to_string(),
        _ => base.format,
    };

    let mut text_corpus = base.filename.clone();
    if !base.sample_lines.is_empty() {
        text_corpus.push('\n');
        text_corpus.push_str(&base.sample_lines.join("\n"));
    }

    let (estimate_cues, non_estimate_cues) = detect_cues(&text_corpus);
    let excel_template = if matches!(format.as_str(), "xlsx" | "xls" | "xlsb" | "ods") {
        Some(detect_excel_template(&base.sheets, &text_corpus))
    } else {
        None
    };
    let recommended_track = recommend_track(
        &format,
        &base.sheets,
        &base.pdf,
        &estimate_cues,
        &non_estimate_cues,
        excel_template.as_deref(),
    );

    Ok(InspectReport {
        filename: base.filename,
        format,
        size_bytes: base.size_bytes,
        sha256: base.sha256,
        estimate_cues,
        non_estimate_cues,
        excel_template,
        recommended_track,
        sheets: base.sheets,
        pdf: base.pdf,
    })
}

pub fn build_reference_bundle(
    path: &Path,
    max_bytes: usize,
    pages: Option<(usize, usize)>,
    max_rows: usize,
) -> Result<String> {
    Ok(reference::build_reference_bundle(
        path,
        max_bytes,
        pages,
        &service_sheets(),
        max_rows,
    )?)
}

fn detect_excel_template(sheets: &Option<Vec<SheetSummary>>, text_corpus: &str) -> String {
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
    if lower.contains("госстройсмета") || contains_token(&lower, "гсс") {
        return "gss".to_string();
    }
    if lower.contains("quantitytakeoff")
        || lower.contains("ведомость объемов работ")
        || lower.contains("ведомость объёмов работ")
    {
        return "vor_p11".to_string();
    }
    if let Some(list) = sheets
        && list.iter().any(|s| s.is_excluded)
    {
        return "smeta_ru".to_string();
    }
    "generic".to_string()
}

fn contains_token(haystack: &str, needle: &str) -> bool {
    let mut offset = 0;
    while let Some(pos) = haystack[offset..].find(needle) {
        let start = offset + pos;
        let end = start + needle.len();
        let before_ok = haystack[..start]
            .chars()
            .next_back()
            .is_none_or(|c| !c.is_alphabetic());
        let after_ok = haystack[end..]
            .chars()
            .next()
            .is_none_or(|c| !c.is_alphabetic());
        if before_ok && after_ok {
            return true;
        }
        offset = end;
    }
    false
}

fn detect_cues(text: &str) -> (Vec<String>, Vec<String>) {
    let lower = text.to_lowercase();
    let estimate_markers: &[(&str, &str, bool)] = &[
        ("lsr", "локальный сметный расчет", false),
        ("lsr", "локальный сметный расчёт", false),
        ("lsr_alt", "локальная смета", false),
        ("421_pr", "421/пр", false),
        ("gesn", "гэсн", true),
        ("fer", "фер", true),
        ("ter", "тер", true),
        ("tsn", "тсн", true),
        ("fgis_cs", "фгис цс", false),
        ("kac_tc", "тц_", false),
        ("vor", "ведомость объемов", false),
        ("vor_alt", "ведомость объёмов", false),
        ("quantity_takeoff", "quantitytakeoff", false),
        ("ks2", "кс-2", false),
        ("ks3", "кс-3", false),
        ("os_ssrss", "сводный сметный расчет", false),
        ("os_ssrss", "сводный сметный расчёт", false),
        ("os_ssrss_alt", "объектная смета", false),
        ("nds", "ндс", true),
        ("fot", "фот", true),
    ];
    let non_estimate_markers = [
        ("contract_draft", "проект контракта"),
        ("contract_alt", "государственный контракт"),
        ("protocol", "протокол подведения итогов"),
        ("aosr", "акт освидетельствования скрытых работ"),
        ("tech_spec", "техническое задание"),
    ];

    let mut est: Vec<String> = Vec::new();
    for (tag, needle, whole_token) in estimate_markers {
        let matched = if *whole_token {
            contains_token(&lower, needle)
        } else {
            lower.contains(needle)
        };
        if matched && !est.iter().any(|existing| existing == tag) {
            est.push((*tag).to_string());
        }
    }
    let non_est: Vec<String> = non_estimate_markers
        .iter()
        .filter(|(_, needle)| lower.contains(needle))
        .map(|(tag, _)| (*tag).to_string())
        .collect();
    (est, non_est)
}

fn recommend_track(
    format: &str,
    _sheets: &Option<Vec<SheetSummary>>,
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

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn short_cues_require_token_boundaries() {
        let (est, non_est) =
            detect_cues("Техническое задание: материалы, характеристики, территория, фото, буфер.");
        assert!(est.is_empty(), "unexpected estimate cues: {est:?}");
        assert_eq!(non_est, vec!["tech_spec"]);

        let (est_hit, _) = detect_cues("Применены расценки ФЕР-01 и ТЕР-02, итог с НДС и ФОТ");
        assert!(est_hit.contains(&"fer".to_string()));
        assert!(est_hit.contains(&"ter".to_string()));
        assert!(est_hit.contains(&"nds".to_string()));
        assert!(est_hit.contains(&"fot".to_string()));
    }

    #[test]
    fn explicit_excel_templates_take_precedence_over_excluded_service_sheets() {
        let sheets = Some(vec![SheetSummary {
            name: "Настройки".to_string(),
            visible: "visible".to_string(),
            is_excluded: true,
            rows: 10,
            cols: 4,
            non_empty_rows: 10,
        }]);
        assert_eq!(
            detect_excel_template(&sheets, "Гранд-Смета 2024"),
            "grand_smeta"
        );
        assert_eq!(detect_excel_template(&sheets, "Обычный текст"), "smeta_ru");
    }

    #[test]
    fn detects_lsr_and_ssrss_with_yo_without_duplicates() {
        let (est_yo, _) = detect_cues("Локальный сметный расчёт № 1 и Сводный сметный расчёт");
        assert_eq!(est_yo, vec!["lsr", "os_ssrss"]);

        let (est_both, _) = detect_cues(
            "Локальный сметный расчет / Локальный сметный расчёт / Сводный сметный расчет / Сводный сметный расчёт",
        );
        assert_eq!(est_both, vec!["lsr", "os_ssrss"]);
    }
}
