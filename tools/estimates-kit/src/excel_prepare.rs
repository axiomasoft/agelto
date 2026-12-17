use std::borrow::Cow;
use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::fs::File;
use std::io::{BufReader, Cursor, Read, Seek};
use std::path::Path;

use anyhow::{Context, Result};
use calamine::{
    Data, Dimensions, Reader, SheetType, SheetVisible, Xls, XlsError, XlsOptions, Xlsb,
};
use encoding_rs::{UTF_16BE, UTF_16LE, WINDOWS_1251};
use quick_xml::events::{BytesRef, BytesStart, Event};
use quick_xml::{Reader as XmlReader, XmlVersion};
use regex::{Regex, RegexBuilder};
use serde::{Deserialize, Serialize};
use zip::ZipArchive;

const TEXT_GRID_ESCAPED_MARKER: &str = "## TEXT_GRID_FORMAT: escaped_v1";
const MANIFEST_PREVIEW_SHEETS: usize = 3;
const MANIFEST_HEAD_ROWS: usize = 30;
const MANIFEST_TAIL_ROWS: usize = 25;
const MAX_ODS_REPEAT_EXPAND: u32 = 1_000;
/// Per-cell text cap for ODS `<text:s text:c="N"/>` expansion (26 bytes of XML -> 32 KB).
const MAX_ODS_CELL_TEXT_BYTES: usize = 131_072;
/// Cell values are cloned per referenced cell (shared strings, merges, ODS repeats):
/// `max_cells` counts cells, not bytes, so a single huge string could exhaust memory
/// long before the `max_text_bytes` output check.
const MAX_SHEET_VALUE_BYTES: usize = 256 * 1024 * 1024;
const MAX_XLSX_ROW: u32 = 1_048_576;
const MAX_XLSX_COL: u32 = 16_384;
const MAX_RAW_CELLS_JSON_BYTES: usize = 1_572_864;
const MAX_CANDIDATE_ROW_LIST: usize = 20_000;

const DEFAULT_EXACT_CI: &[&str] = &[
    "RV_DATA",
    "Source",
    "Sourse",
    "SourceObSm",
    "SourseObsm",
    "SmtRes",
    "EtalonRes",
    "ClcRes",
    "Переменные",
    "Параметры",
    "Настройки",
    "Справочник",
    "Индексы_служ",
    "Титул",
    "Титульный лист",
    "Оглавление",
    "Реестр",
];

const DEFAULT_REGEX_PATTERNS: &[&str] = &[
    "^RV_.*$",
    "^Source.*$",
    "^Sourse.*$",
    "^.*Res$",
    "^Переменн.*$",
    "^Служебн.*$",
    "^Справочн.*$",
];

const DEFAULT_SMETA_RU_SHEETS: &[&str] = &[
    "Source",
    "Sourse",
    "SourceObSm",
    "SourseObsm",
    "SmtRes",
    "EtalonRes",
    "ClcRes",
];

#[derive(Debug, Clone)]
pub struct ExcelPrepareConfig {
    pub extension: Option<String>,
    pub filter_rules: SheetFilterRules,
    pub max_rows: usize,
    pub max_cells: usize,
    pub max_zip_entries: usize,
    pub max_decoded_bytes: usize,
    pub max_compression_ratio: usize,
    pub max_text_bytes: usize,
    pub check_xml_entities: bool,
    pub include_raw_cells: bool,
}

#[derive(Debug, Clone, Deserialize)]
pub struct SheetFilterRules {
    #[serde(default)]
    pub exact_ci: Option<Vec<String>>,
    #[serde(default)]
    pub regex_patterns: Option<Vec<String>>,
    #[serde(default)]
    pub smeta_ru_sheets: Option<Vec<String>>,
}

impl Default for SheetFilterRules {
    fn default() -> Self {
        Self {
            exact_ci: Some(DEFAULT_EXACT_CI.iter().map(|s| (*s).to_owned()).collect()),
            regex_patterns: Some(
                DEFAULT_REGEX_PATTERNS
                    .iter()
                    .map(|s| (*s).to_owned())
                    .collect(),
            ),
            smeta_ru_sheets: Some(
                DEFAULT_SMETA_RU_SHEETS
                    .iter()
                    .map(|s| (*s).to_owned())
                    .collect(),
            ),
        }
    }
}

pub fn load_filter_rules(path: &Path) -> Result<SheetFilterRules> {
    let raw = std::fs::read_to_string(path)
        .with_context(|| format!("failed to read filter config {}", path.display()))?;
    let mut rules: SheetFilterRules = serde_json::from_str(&raw)
        .with_context(|| format!("invalid filter config JSON {}", path.display()))?;
    if rules.exact_ci.is_none() {
        rules.exact_ci = Some(DEFAULT_EXACT_CI.iter().map(|s| (*s).to_owned()).collect());
    }
    if rules.regex_patterns.is_none() {
        rules.regex_patterns = Some(
            DEFAULT_REGEX_PATTERNS
                .iter()
                .map(|s| (*s).to_owned())
                .collect(),
        );
    }
    if rules.smeta_ru_sheets.is_none() {
        rules.smeta_ru_sheets = Some(
            DEFAULT_SMETA_RU_SHEETS
                .iter()
                .map(|s| (*s).to_owned())
                .collect(),
        );
    }
    Ok(rules)
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ErrorKind {
    Security,
    Corrupt,
    Limit,
}

#[derive(Debug, Clone, Serialize)]
pub struct ExcelPrepareFailure {
    pub ok: bool,
    pub kind: ErrorKind,
    pub code: String,
    pub message: String,
    pub all_non_empty_sheets_service: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct VisibleSheetMeta {
    pub name: String,
    pub rows: usize,
    pub cols: usize,
    pub sheet_state: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct SheetPreviewMeta {
    pub sheet: String,
    pub rows: usize,
    pub cols: usize,
    pub head_rows: Vec<String>,
    pub tail_rows: Vec<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct CandidateSheetSummary {
    pub sheet: String,
    pub non_empty_rows: usize,
    pub candidate_rows: usize,
    pub candidate_physical_rows: usize,
    pub priced_rows: usize,
    pub quantity_rows: usize,
    pub header_rows: usize,
    pub total_rows: usize,
    pub excel_rows: Vec<u32>,
    pub truncated: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct CandidateRowCandidates {
    pub total_candidate_rows: usize,
    pub total_priced_rows: usize,
    pub total_quantity_rows: usize,
    pub sheets: Vec<CandidateSheetSummary>,
}

#[derive(Debug, Clone, Serialize)]
pub struct WorkbookManifest {
    pub visible_sheets: Vec<VisibleSheetMeta>,
    pub hidden_structured_sheets: Vec<String>,
    pub filtered_service_sheets: Vec<String>,
    pub has_smeta_ru_source_sheets: bool,
    pub preserved_smeta_ru_fallback: bool,
    pub previews: Vec<SheetPreviewMeta>,
    pub candidate_row_candidates: CandidateRowCandidates,
}

#[derive(Debug, Clone, Serialize)]
pub struct RawColumnMeta {
    pub col: u32,
    pub letter: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct RawCellEntry {
    pub row: u32,
    pub col: u32,
    pub cell: String,
    pub raw: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub formula: Option<String>,
    #[serde(rename = "type")]
    pub cell_type: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct RawSheetIndex {
    pub sheet: String,
    pub sheet_number: usize,
    pub non_empty_cells: usize,
    pub formula_cells: usize,
    pub columns: Vec<RawColumnMeta>,
    pub cells: Vec<RawCellEntry>,
}

#[derive(Debug, Clone, Serialize)]
pub struct RawCellsIndex {
    pub truncated: bool,
    pub total_non_empty_cells: usize,
    pub total_formula_cells: usize,
    pub sheets: Vec<RawSheetIndex>,
}

#[derive(Debug, Clone, Serialize)]
pub struct ExcelPrepareSuccess {
    pub ok: bool,
    pub text: String,
    pub sheets: usize,
    pub rows: usize,
    pub hidden_structured_sheets: Vec<String>,
    pub workbook_manifest: WorkbookManifest,
    pub position_manifest: serde_json::Value,
    pub candidate_row_candidates: CandidateRowCandidates,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub raw_cells: Option<RawCellsIndex>,
}

pub enum PrepareOutcome {
    Ok(Box<ExcelPrepareSuccess>),
    Rejected(ExcelPrepareFailure),
}

impl PrepareOutcome {
    fn reject(kind: ErrorKind, code: &str, message: impl Into<String>) -> Self {
        Self::Rejected(ExcelPrepareFailure {
            ok: false,
            kind,
            code: code.to_owned(),
            message: message.into(),
            all_non_empty_sheets_service: false,
        })
    }

    fn reject_service_only(kind: ErrorKind, code: &str, message: impl Into<String>) -> Self {
        Self::Rejected(ExcelPrepareFailure {
            ok: false,
            kind,
            code: code.to_owned(),
            message: message.into(),
            all_non_empty_sheets_service: true,
        })
    }

    pub fn exit_code(&self) -> i32 {
        match self {
            Self::Ok(_) => 0,
            Self::Rejected(err) => match err.kind {
                ErrorKind::Security | ErrorKind::Corrupt => 2,
                ErrorKind::Limit => 3,
            },
        }
    }
}

struct CompiledSheetFilter {
    exact_ci: HashSet<String>,
    regexes: Vec<Regex>,
    smeta_ru: HashSet<String>,
}

impl CompiledSheetFilter {
    fn compile(rules: &SheetFilterRules) -> Self {
        let exact_list: Vec<&str> = match &rules.exact_ci {
            Some(v) => v.iter().map(String::as_str).collect(),
            None => DEFAULT_EXACT_CI.to_vec(),
        };
        let exact_ci = exact_list
            .into_iter()
            .map(|s| s.trim().to_lowercase())
            .filter(|s| !s.is_empty())
            .collect();

        let pattern_list: Vec<&str> = match &rules.regex_patterns {
            Some(v) => v.iter().map(String::as_str).collect(),
            None => DEFAULT_REGEX_PATTERNS.to_vec(),
        };
        let mut regexes = Vec::new();
        for pattern in pattern_list {
            if pattern.is_empty() {
                continue;
            }
            if let Ok(re) = RegexBuilder::new(pattern)
                .case_insensitive(true)
                .unicode(true)
                .build()
            {
                regexes.push(re);
            }
        }

        let smeta_list: Vec<&str> = match &rules.smeta_ru_sheets {
            Some(v) => v.iter().map(String::as_str).collect(),
            None => DEFAULT_SMETA_RU_SHEETS.to_vec(),
        };
        let smeta_ru = smeta_list
            .into_iter()
            .map(|s| s.trim().to_lowercase())
            .filter(|s| !s.is_empty())
            .collect();

        Self {
            exact_ci,
            regexes,
            smeta_ru,
        }
    }

    fn is_smeta_ru_structured(&self, title: &str) -> bool {
        self.smeta_ru.contains(&title.trim().to_lowercase())
    }

    fn is_service_sheet(&self, title: &str) -> bool {
        let trimmed = title.trim();
        let lower = trimmed.to_lowercase();
        if self.exact_ci.contains(&lower) {
            return true;
        }
        self.regexes.iter().any(|re| re.is_match(trimmed))
    }

    fn headers_have_eligible_sheet(&self, headers: &[(String, String)]) -> bool {
        let mut has_regular = false;
        let mut has_smeta = false;
        for (name, state) in headers {
            if state == "visible" && !self.is_service_sheet(name) {
                has_regular = true;
            }
            if self.is_smeta_ru_structured(name) {
                has_smeta = true;
            }
        }
        has_regular || has_smeta
    }
}

#[derive(Debug, Clone, Copy)]
struct MergeRange {
    start_row: u32,
    start_col: u32,
    end_row: u32,
    end_col: u32,
}

impl MergeRange {
    fn area(self) -> usize {
        let rows = (self.end_row as usize).saturating_sub(self.start_row as usize) + 1;
        let cols = (self.end_col as usize).saturating_sub(self.start_col as usize) + 1;
        rows.saturating_mul(cols)
    }
}

#[derive(Debug, Clone)]
struct ParsedSheet {
    name: String,
    state: String,
    values: BTreeMap<(u32, u32), String>,
    merges: Vec<MergeRange>,
    formulas: BTreeMap<(u32, u32), String>,
    cell_types: BTreeMap<(u32, u32), &'static str>,
}

struct PreparedSheet {
    name: String,
    state: String,
    rows: BTreeMap<u32, BTreeMap<u32, String>>,
    columns: Vec<u32>,
    formulas: BTreeMap<(u32, u32), String>,
    cell_types: BTreeMap<(u32, u32), &'static str>,
}

#[derive(Debug)]
enum InternalError {
    Reject(ErrorKind, &'static str, String, bool),
}

impl InternalError {
    fn security(code: &'static str, msg: impl Into<String>) -> Self {
        Self::Reject(ErrorKind::Security, code, msg.into(), false)
    }

    fn corrupt(code: &'static str, msg: impl Into<String>) -> Self {
        Self::Reject(ErrorKind::Corrupt, code, msg.into(), false)
    }

    fn limit(code: &'static str, msg: impl Into<String>, service_only: bool) -> Self {
        Self::Reject(ErrorKind::Limit, code, msg.into(), service_only)
    }

    fn into_outcome(self) -> PrepareOutcome {
        match self {
            Self::Reject(kind, code, message, service_only) => {
                if service_only {
                    PrepareOutcome::reject_service_only(kind, code, message)
                } else {
                    PrepareOutcome::reject(kind, code, message)
                }
            }
        }
    }
}

pub fn prepare_workbook(path: &Path, config: &ExcelPrepareConfig) -> PrepareOutcome {
    match prepare_workbook_inner(path, config) {
        Ok(outcome) => outcome,
        Err(err) => err.into_outcome(),
    }
}

fn prepare_workbook_inner(
    path: &Path,
    config: &ExcelPrepareConfig,
) -> std::result::Result<PrepareOutcome, InternalError> {
    let raw_path = path.to_string_lossy();
    if raw_path.contains("://") || raw_path.contains('\0') {
        return Err(InternalError::security(
            "invalid_path",
            "Путь к файлу содержит недопустимую потоковую обёртку или нулевой байт.",
        ));
    }

    let file = File::open(path).map_err(|err| {
        InternalError::corrupt(
            "open_failed",
            format!("Не удалось открыть файл таблицы: {err}"),
        )
    })?;
    let meta = file.metadata().map_err(|err| {
        InternalError::corrupt(
            "stat_failed",
            format!("Не удалось прочитать метаданные файла: {err}"),
        )
    })?;
    if !meta.is_file() {
        return Err(InternalError::corrupt(
            "not_a_file",
            "Указанный путь не является обычным файлом.",
        ));
    }

    let ext = resolve_extension(path, config.extension.as_deref())?;
    let filter = CompiledSheetFilter::compile(&config.filter_rules);

    let parsed_sheets = match ext.as_str() {
        "xlsx" | "xlsm" => parse_xlsx_container(file, config, &filter)?,
        "ods" => parse_ods_container(file, config, &filter)?,
        "xlsb" => parse_xlsb_container(file, config, &filter)?,
        "xls" => parse_xls_container(file, config, &filter)?,
        other => {
            return Err(InternalError::corrupt(
                "unsupported_extension",
                format!("Неподдерживаемое расширение таблицы: {other}"),
            ));
        }
    };

    build_prepare_outcome(parsed_sheets, config, &filter)
}

fn resolve_extension(path: &Path, override_ext: Option<&str>) -> Result<String, InternalError> {
    let raw = match override_ext {
        Some(ext) if !ext.trim().is_empty() => ext.trim().to_ascii_lowercase(),
        _ => path
            .extension()
            .and_then(|s| s.to_str())
            .map(str::to_ascii_lowercase)
            .unwrap_or_default(),
    };
    match raw.as_str() {
        "xlsx" | "xlsm" | "ods" | "xlsb" | "xls" => Ok(raw),
        _ => Err(InternalError::corrupt(
            "unsupported_extension",
            format!("Неизвестное или неподдерживаемое расширение таблицы: '{raw}'."),
        )),
    }
}

struct ZipPreflightIndex {
    lower_to_actual: HashMap<String, String>,
    decoded_cache: HashMap<String, Vec<u8>>,
    total_decoded: usize,
    total_compressed: usize,
}

impl ZipPreflightIndex {
    fn actual_name(&self, canonical: &str) -> Option<&str> {
        self.lower_to_actual
            .get(&canonical.to_ascii_lowercase())
            .map(String::as_str)
    }

    fn read_entry_bytes<R: Read + Seek>(
        &mut self,
        zip: &mut ZipArchive<R>,
        entry_name: &str,
        config: &ExcelPrepareConfig,
        count_towards_ratio: bool,
    ) -> std::result::Result<Vec<u8>, InternalError> {
        if let Some(cached) = self.decoded_cache.get(entry_name) {
            return Ok(cached.clone());
        }

        let mut entry = zip.by_name(entry_name).map_err(|err| {
            InternalError::corrupt(
                "zip_entry_open_failed",
                format!("Не удалось открыть запись {entry_name} в ZIP-контейнере: {err}"),
            )
        })?;
        let comp_size = usize::try_from(entry.compressed_size()).unwrap_or(usize::MAX);
        let max_entry_allowed = config
            .max_decoded_bytes
            .saturating_sub(self.total_decoded)
            .max(1);

        let data = read_bounded_stream(&mut entry, max_entry_allowed, || {
            format!("Распакованный размер записи {entry_name} превышает лимит max_decoded_bytes.")
        })?;
        drop(entry);

        self.total_decoded = self.total_decoded.checked_add(data.len()).ok_or_else(|| {
            InternalError::security("decoded_overflow", "Переполнение размера ZIP.")
        })?;
        if self.total_decoded > config.max_decoded_bytes {
            return Err(InternalError::security(
                "max_decoded_bytes",
                "Суммарный распакованный объём офисного документа превышает лимит размера.",
            ));
        }

        if count_towards_ratio {
            self.total_compressed = self.total_compressed.saturating_add(comp_size);
        }

        if is_xml_or_rels(entry_name) && config.check_xml_entities {
            scan_prohibited_xml_bytes(&data, entry_name)?;
        }

        self.decoded_cache
            .insert(entry_name.to_owned(), data.clone());
        Ok(data)
    }
}

fn preflight_zip_archive<R: Read + Seek>(
    zip: &mut ZipArchive<R>,
    config: &ExcelPrepareConfig,
) -> std::result::Result<ZipPreflightIndex, InternalError> {
    if zip.len() > config.max_zip_entries {
        return Err(InternalError::security(
            "max_zip_entries",
            "Количество записей в ZIP-контейнере офисного документа превышает лимит.",
        ));
    }

    let mut lower_to_actual = HashMap::with_capacity(zip.len());
    let mut xml_or_rels_names = Vec::new();
    let mut header_decoded_sum: usize = 0;
    let mut header_compressed_sum: usize = 0;

    for idx in 0..zip.len() {
        let entry = zip.by_index(idx).map_err(|err| {
            InternalError::corrupt(
                "zip_stat_failed",
                format!("Не удалось прочитать метаданные ZIP-контейнера офисного документа: {err}"),
            )
        })?;

        if let Some(mode) = entry.unix_mode()
            && (mode & 0o170_000) == 0o120_000
        {
            return Err(InternalError::security(
                "zip_symlink",
                "ZIP-контейнер содержит символическую ссылку.",
            ));
        }

        let name = entry
            .name()
            .map_err(|err| {
                InternalError::corrupt(
                    "zip_name_invalid",
                    format!("Некорректное имя записи в ZIP-контейнере: {err}"),
                )
            })?
            .into_owned();
        if !is_safe_zip_entry_name(&name) {
            return Err(InternalError::security(
                "unsafe_zip_path",
                format!("Небезопасное имя записи в ZIP-контейнере: {name}"),
            ));
        }

        let declared_size = usize::try_from(entry.size()).unwrap_or(usize::MAX);
        let declared_comp = usize::try_from(entry.compressed_size()).unwrap_or(usize::MAX);

        header_decoded_sum = header_decoded_sum
            .checked_add(declared_size)
            .ok_or_else(|| {
                InternalError::security("decoded_overflow", "Переполнение размера ZIP.")
            })?;
        if header_decoded_sum > config.max_decoded_bytes {
            return Err(InternalError::security(
                "max_decoded_bytes",
                "Суммарный распакованный объём офисного документа превышает лимит размера.",
            ));
        }
        header_compressed_sum = header_compressed_sum.saturating_add(declared_comp);

        if !entry.is_dir() && is_xml_or_rels(&name) {
            if declared_size > config.max_decoded_bytes {
                return Err(InternalError::security(
                    "max_decoded_bytes",
                    format!("XML-запись {name} превышает лимит размера."),
                ));
            }
            xml_or_rels_names.push(name.clone());
        }

        lower_to_actual.insert(name.to_ascii_lowercase(), name);
    }

    if header_decoded_sum > 0
        && (header_compressed_sum == 0
            || (header_decoded_sum as f64) / (header_compressed_sum as f64)
                > (config.max_compression_ratio as f64))
    {
        return Err(InternalError::security(
            "max_compression_ratio",
            "Коэффициент сжатия ZIP-контейнера офисного документа превышает допустимый лимит.",
        ));
    }

    let mut index = ZipPreflightIndex {
        lower_to_actual,
        decoded_cache: HashMap::new(),
        total_decoded: 0,
        total_compressed: 0,
    };

    for entry_name in xml_or_rels_names {
        let data = index.read_entry_bytes(zip, &entry_name, config, true)?;
        ensure_no_xml_doctype(&data, &entry_name)?;
    }

    if index.total_decoded > 0
        && (index.total_compressed == 0
            || (index.total_decoded as f64) / (index.total_compressed as f64)
                > (config.max_compression_ratio as f64))
    {
        return Err(InternalError::security(
            "max_compression_ratio_actual",
            "Фактический коэффициент сжатия ZIP-контейнера превышает допустимый лимит.",
        ));
    }

    Ok(index)
}

fn is_safe_zip_entry_name(name: &str) -> bool {
    if name.is_empty() || name.contains('\0') || name.contains('\\') || name.starts_with('/') {
        return false;
    }
    !name.split('/').any(|seg| seg == "..")
}

fn is_xml_or_rels(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    lower.ends_with(".xml") || lower.ends_with(".rels")
}

fn read_bounded_stream<R: Read>(
    reader: &mut R,
    max_bytes: usize,
    limit_msg: impl FnOnce() -> String,
) -> std::result::Result<Vec<u8>, InternalError> {
    let mut buf = Vec::new();
    let mut chunk = [0u8; 65_536];
    loop {
        let n = reader.read(&mut chunk).map_err(|err| {
            InternalError::corrupt("zip_read_failed", format!("Ошибка чтения потока: {err}"))
        })?;
        if n == 0 {
            break;
        }
        if buf.len().saturating_add(n) > max_bytes {
            return Err(InternalError::security("max_decoded_bytes", limit_msg()));
        }
        buf.extend_from_slice(&chunk[..n]);
    }
    Ok(buf)
}

fn scan_prohibited_xml_bytes(
    bytes: &[u8],
    entry_name: &str,
) -> std::result::Result<(), InternalError> {
    if has_prohibited_xml_encoding(bytes) {
        return Err(InternalError::security(
            "prohibited_xml_encoding",
            format!("XML-запись {entry_name} содержит запрещённую кодировку XML-пролога."),
        ));
    }

    if bytes.contains(&0x1B) {
        return Err(InternalError::security(
            "prohibited_xml_escape",
            format!("XML-запись {entry_name} содержит управляющий символ ESC."),
        ));
    }

    let stripped: Vec<u8> = bytes.iter().copied().filter(|&b| b != 0).collect();
    if contains_ascii_ci(&stripped, b"+ADw-")
        || contains_ascii_ci(&stripped, b"<!doctype")
        || contains_ascii_ci(&stripped, b"<!entity")
    {
        return Err(InternalError::security(
            "prohibited_xml_entity",
            format!(
                "XML-запись {entry_name} недоступна, превышает лимит размера или содержит DOCTYPE/ENTITY."
            ),
        ));
    }

    Ok(())
}

fn contains_ascii_ci(haystack: &[u8], needle: &[u8]) -> bool {
    if needle.is_empty() || haystack.len() < needle.len() {
        return false;
    }
    haystack
        .windows(needle.len())
        .any(|w| w.eq_ignore_ascii_case(needle))
}

fn has_prohibited_xml_encoding(bytes: &[u8]) -> bool {
    let head = &bytes[..bytes.len().min(4096)];
    let stripped: Vec<u8> = head.iter().copied().filter(|&b| b != 0).collect();
    let trimmed = trim_leading_boms_and_ws(&stripped);

    if !trimmed.starts_with(b"<?xml") {
        return false;
    }

    let Some(end_idx) = trimmed.windows(2).position(|w| w == b"?>") else {
        return true;
    };

    let decl = String::from_utf8_lossy(&trimmed[5..end_idx]);
    if let Some(enc) = extract_xml_encoding_attr(&decl) {
        let upper = enc.to_ascii_uppercase();
        !matches!(
            upper.as_str(),
            "UTF-8" | "UTF-16" | "UTF-16LE" | "UTF-16BE" | "WINDOWS-1251" | "CP1251"
        )
    } else {
        false
    }
}

fn trim_leading_boms_and_ws(mut s: &[u8]) -> &[u8] {
    loop {
        if let Some(rest) = s.strip_prefix(&[0xEF, 0xBB, 0xBF]) {
            s = rest;
        } else if let Some(rest) = s.strip_prefix(&[0xFF, 0xFE]) {
            s = rest;
        } else if let Some(rest) = s.strip_prefix(&[0xFE, 0xFF]) {
            s = rest;
        } else if let Some((first, rest)) = s.split_first()
            && first.is_ascii_whitespace()
        {
            s = rest;
        } else {
            break;
        }
    }
    s
}

fn extract_xml_encoding_attr(decl: &str) -> Option<&str> {
    let lower = decl.to_ascii_lowercase();
    let bytes = lower.as_bytes();
    let mut pos = 0;
    while let Some(rel) = lower[pos..].find("encoding") {
        let idx = pos + rel;
        let boundary_before =
            idx == 0 || (!bytes[idx - 1].is_ascii_alphanumeric() && bytes[idx - 1] != b'_');
        if boundary_before {
            let mut cursor = idx + "encoding".len();
            while cursor < decl.len() && decl.as_bytes()[cursor].is_ascii_whitespace() {
                cursor += 1;
            }
            if decl.as_bytes().get(cursor) == Some(&b'=') {
                cursor += 1;
                while cursor < decl.len() && decl.as_bytes()[cursor].is_ascii_whitespace() {
                    cursor += 1;
                }
                if let Some(&quote) = decl.as_bytes().get(cursor)
                    && (quote == b'"' || quote == b'\'')
                {
                    let start = cursor + 1;
                    if let Some(end_rel) = decl[start..].find(quote as char) {
                        return Some(&decl[start..start + end_rel]);
                    }
                }
            }
        }
        pos = idx + "encoding".len();
    }
    None
}

fn decode_xml_to_utf8(bytes: &[u8]) -> Cow<'_, str> {
    if bytes.starts_with(&[0xFF, 0xFE]) {
        let (cow, _, _) = UTF_16LE.decode(&bytes[2..]);
        return Cow::Owned(cow.into_owned());
    }
    if bytes.starts_with(&[0xFE, 0xFF]) {
        let (cow, _, _) = UTF_16BE.decode(&bytes[2..]);
        return Cow::Owned(cow.into_owned());
    }
    let clean = bytes.strip_prefix(&[0xEF, 0xBB, 0xBF]).unwrap_or(bytes);
    if has_declared_encoding(clean, &["WINDOWS-1251", "CP1251"]) {
        let (cow, _, _) = WINDOWS_1251.decode(clean);
        return Cow::Owned(cow.into_owned());
    }
    if let Ok(s) = std::str::from_utf8(clean) {
        return Cow::Borrowed(s);
    }
    String::from_utf8_lossy(clean)
}

fn has_declared_encoding(bytes: &[u8], expected: &[&str]) -> bool {
    let head = &bytes[..bytes.len().min(512)];
    let lossy = String::from_utf8_lossy(head);
    let trimmed = lossy.trim_start();
    let Some(rest) = trimmed.strip_prefix("<?xml") else {
        return false;
    };
    let Some(end) = rest.find("?>") else {
        return false;
    };
    let Some(enc) = extract_xml_encoding_attr(&rest[..end]) else {
        return false;
    };
    expected.iter().any(|e| enc.eq_ignore_ascii_case(e))
}

fn ensure_no_xml_doctype(bytes: &[u8], entry_name: &str) -> std::result::Result<(), InternalError> {
    let xml = decode_xml_to_utf8(bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    reader.config_mut().trim_text(false);
    let mut buf = Vec::new();
    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::DocType(_)) => {
                return Err(InternalError::security(
                    "xml_doctype",
                    format!("XML-запись {entry_name} содержит запрещённое объявление DOCTYPE."),
                ));
            }
            Ok(Event::Eof) => break,
            Err(err) => {
                return Err(InternalError::corrupt(
                    "malformed_xml",
                    format!("Некорректный XML в записи {entry_name}: {err}"),
                ));
            }
            _ => {}
        }
        buf.clear();
    }
    Ok(())
}

fn resolve_zip_relative_target(base_dir: &str, target: &str) -> Option<String> {
    let normalized = target.trim().replace('\\', "/");
    if normalized.is_empty() || normalized.contains("://") || normalized.contains('\0') {
        return None;
    }

    let raw_path = if let Some(stripped) = normalized.strip_prefix('/') {
        stripped.trim_start_matches('/').to_owned()
    } else if !base_dir.is_empty() {
        format!("{base_dir}/{normalized}")
    } else {
        normalized
    };

    let mut stack: Vec<&str> = Vec::new();
    for seg in raw_path.split('/') {
        if seg.is_empty() || seg == "." {
            continue;
        }
        if seg == ".." {
            stack.pop()?;
            continue;
        }
        stack.push(seg);
    }

    if stack.is_empty() {
        None
    } else {
        Some(stack.join("/"))
    }
}

#[derive(Debug, Clone)]
struct RelationshipTarget {
    target: String,
    rel_type: String,
    external: bool,
}

fn parse_relationships(
    bytes: &[u8],
    entry_name: &str,
) -> std::result::Result<HashMap<String, RelationshipTarget>, InternalError> {
    let xml = decode_xml_to_utf8(bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    let mut rels = HashMap::new();
    let mut buf = Vec::new();

    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::DocType(_)) => {
                return Err(InternalError::security(
                    "xml_doctype",
                    format!("Файл связей {entry_name} содержит DOCTYPE."),
                ));
            }
            Ok(Event::Start(ref e) | Event::Empty(ref e))
                if e.local_name().as_ref() == "Relationship" =>
            {
                let mut id = None;
                let mut target = None;
                let mut rel_type = String::new();
                let mut target_mode = String::new();

                for attr in e.attributes() {
                    let attr = attr.map_err(|err| {
                        InternalError::corrupt("bad_attr", format!("Ошибка атрибута XML: {err}"))
                    })?;
                    let key = attr.key.as_ref();
                    let val = attr
                        .normalized_value(XmlVersion::Implicit1_0)
                        .map_err(|err| {
                            InternalError::corrupt(
                                "bad_attr",
                                format!("Ошибка атрибута XML: {err}"),
                            )
                        })?
                        .into_owned();
                    match key {
                        "Id" => id = Some(val),
                        "Target" => target = Some(val),
                        "Type" => rel_type = val,
                        "TargetMode" => target_mode = val.to_ascii_lowercase(),
                        _ => {}
                    }
                }

                let external = target_mode == "external"
                    || (!target_mode.is_empty() && target_mode != "internal");
                match (id, target) {
                    (Some(rid), Some(t)) if !rid.is_empty() && !t.is_empty() => {
                        rels.insert(
                            rid,
                            RelationshipTarget {
                                target: t,
                                rel_type,
                                external,
                            },
                        );
                    }
                    _ => {
                        if rel_type.ends_with("/worksheet")
                            || rel_type.ends_with("/chartsheet")
                            || rel_type.ends_with("/officeDocument")
                        {
                            return Err(InternalError::security(
                                "invalid_relationship",
                                format!("Некорректная связь в {entry_name}."),
                            ));
                        }
                    }
                }
            }
            Ok(Event::Eof) => break,
            Err(err) => {
                return Err(InternalError::corrupt(
                    "malformed_rels",
                    format!("Ошибка разбора связей {entry_name}: {err}"),
                ));
            }
            _ => {}
        }
        buf.clear();
    }

    Ok(rels)
}

fn resolve_workbook_entry(
    index: &ZipPreflightIndex,
    default_path: &str,
) -> std::result::Result<String, InternalError> {
    if let Some(rels_name) = index.actual_name("_rels/.rels")
        && let Some(bytes) = index.decoded_cache.get(rels_name)
    {
        let rels = parse_relationships(bytes, rels_name)?;
        let mut selected: Option<&RelationshipTarget> = None;
        for rel in rels.values() {
            if rel.rel_type.ends_with("/officeDocument") {
                if rel.external {
                    return Err(InternalError::security(
                        "external_workbook_rel",
                        "Корневая связь officeDocument указывает на внешний ресурс.",
                    ));
                }
                if selected.is_none() {
                    selected = Some(rel);
                }
            }
        }
        if let Some(rel) = selected {
            let resolved = resolve_zip_relative_target("", &rel.target).ok_or_else(|| {
                InternalError::security(
                    "traversing_workbook_rel",
                    "Корневая связь officeDocument содержит недопустимый путь.",
                )
            })?;
            let actual = index.actual_name(&resolved).ok_or_else(|| {
                InternalError::security(
                    "missing_workbook_target",
                    format!("Целевой файл книги {resolved} отсутствует в архиве."),
                )
            })?;
            return Ok(actual.to_owned());
        }
    }

    index
        .actual_name(default_path)
        .map(str::to_owned)
        .ok_or_else(|| {
            InternalError::corrupt(
                "missing_workbook",
                format!("Не найден корневой файл книги {default_path}."),
            )
        })
}

fn attr_by_local_name(
    e: &BytesStart<'_>,
    target_local: &str,
) -> Result<Option<String>, InternalError> {
    for attr in e.attributes() {
        let attr = attr.map_err(|err| {
            InternalError::corrupt("bad_attr", format!("Ошибка атрибута XML: {err}"))
        })?;
        if attr.key.local_name().as_ref() == target_local {
            let val = attr
                .normalized_value(XmlVersion::Implicit1_0)
                .map_err(|err| {
                    InternalError::corrupt("bad_attr", format!("Ошибка атрибута XML: {err}"))
                })?
                .into_owned();
            return Ok(Some(val));
        }
    }
    Ok(None)
}

#[derive(Debug)]
struct XlsxWorkbookSheet {
    name: String,
    state: String,
    path: String,
    is_worksheet: bool,
}

fn parse_xlsx_container(
    file: File,
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<Vec<ParsedSheet>, InternalError> {
    let mut zip = ZipArchive::new(BufReader::new(file)).map_err(|err| {
        InternalError::corrupt(
            "invalid_zip",
            format!("Не удалось открыть ZIP-контейнер офисного документа: {err}"),
        )
    })?;
    let mut index = preflight_zip_archive(&mut zip, config)?;
    let workbook_path = resolve_workbook_entry(&index, "xl/workbook.xml")?;

    let workbook_bytes = index.read_entry_bytes(&mut zip, &workbook_path, config, false)?;
    let workbook_xml = decode_xml_to_utf8(&workbook_bytes);

    struct RawSheetDecl {
        name: String,
        state: String,
        rid: String,
    }

    let mut raw_sheets = Vec::new();
    {
        let mut reader = XmlReader::from_str(workbook_xml.as_ref());
        let mut buf = Vec::new();
        loop {
            match reader.read_event_into(&mut buf) {
                Ok(Event::Start(ref e) | Event::Empty(ref e))
                    if e.local_name().as_ref() == "sheet" =>
                {
                    let name = attr_by_local_name(e, "name")?.unwrap_or_default();
                    let state = attr_by_local_name(e, "state")?
                        .filter(|s| !s.is_empty())
                        .unwrap_or_else(|| "visible".to_owned());
                    let rid = attr_by_local_name(e, "id")?.unwrap_or_default();

                    if rid.is_empty() {
                        return Err(InternalError::security(
                            "missing_sheet_rid",
                            "Лист книги не содержит обязательного идентификатора связи r:id.",
                        ));
                    }
                    if !name.is_empty() {
                        raw_sheets.push(RawSheetDecl { name, state, rid });
                    }
                }
                Ok(Event::Eof) => break,
                Err(err) => {
                    return Err(InternalError::corrupt(
                        "malformed_workbook_xml",
                        format!("Ошибка разбора workbook.xml: {err}"),
                    ));
                }
                _ => {}
            }
            buf.clear();
        }
    }

    let (base_dir, file_name) = match workbook_path.rsplit_once('/') {
        Some((d, f)) => (d, f),
        None => ("", workbook_path.as_str()),
    };
    let rels_canonical = if base_dir.is_empty() {
        format!("_rels/{file_name}.rels")
    } else {
        format!("{base_dir}/_rels/{file_name}.rels")
    };

    let rels_map = match index.actual_name(&rels_canonical).map(str::to_owned) {
        Some(actual_rels) => {
            let bytes = index.read_entry_bytes(&mut zip, &actual_rels, config, false)?;
            parse_relationships(&bytes, &actual_rels)?
        }
        None => {
            if !raw_sheets.is_empty() {
                return Err(InternalError::security(
                    "missing_workbook_rels",
                    "Отсутствует файл связей листов workbook.xml.rels.",
                ));
            }
            HashMap::new()
        }
    };

    let mut workbook_sheets = Vec::with_capacity(raw_sheets.len());
    let mut referenced_sheet_paths = HashSet::new();

    for decl in raw_sheets {
        let rel = rels_map.get(&decl.rid).ok_or_else(|| {
            InternalError::security(
                "unknown_sheet_rid",
                format!("Неизвестный идентификатор связи листа {}", decl.rid),
            )
        })?;
        if rel.external {
            return Err(InternalError::security(
                "external_sheet_rel",
                "Связь листа указывает на внешний ресурс.",
            ));
        }
        if !rel.rel_type.is_empty()
            && !rel.rel_type.ends_with("/worksheet")
            && !rel.rel_type.ends_with("/chartsheet")
        {
            return Err(InternalError::security(
                "unexpected_sheet_rel_type",
                "Некорректный тип связи листа.",
            ));
        }

        let resolved = resolve_zip_relative_target(base_dir, &rel.target).ok_or_else(|| {
            InternalError::security(
                "traversing_sheet_rel",
                "Путь связи листа выходит за пределы архива.",
            )
        })?;
        let actual_path = index
            .actual_name(&resolved)
            .ok_or_else(|| {
                InternalError::security(
                    "missing_sheet_target",
                    format!("Отсутствует файл листа {resolved}."),
                )
            })?
            .to_owned();

        let is_worksheet = !rel.rel_type.ends_with("/chartsheet");
        referenced_sheet_paths.insert(actual_path.clone());
        workbook_sheets.push(XlsxWorkbookSheet {
            name: decl.name,
            state: decl.state,
            path: actual_path,
            is_worksheet,
        });
    }

    let mut extra_worksheet_paths = Vec::new();
    for rel in rels_map.values() {
        if rel.rel_type.ends_with("/worksheet") || rel.rel_type.ends_with("/chartsheet") {
            if rel.external {
                return Err(InternalError::security(
                    "external_sheet_rel",
                    "Связь листа указывает на внешний ресурс.",
                ));
            }
            let resolved = resolve_zip_relative_target(base_dir, &rel.target).ok_or_else(|| {
                InternalError::security(
                    "traversing_sheet_rel",
                    "Путь связи листа выходит за пределы архива.",
                )
            })?;
            let actual = index
                .actual_name(&resolved)
                .ok_or_else(|| {
                    InternalError::security(
                        "missing_sheet_target",
                        format!("Отсутствует файл листа {resolved}."),
                    )
                })?
                .to_owned();
            if !referenced_sheet_paths.contains(&actual) && rel.rel_type.ends_with("/worksheet") {
                extra_worksheet_paths.push(actual);
            }
        }
    }

    let shared_strings =
        parse_xlsx_shared_strings(&mut zip, &mut index, config, base_dir, &rels_map)?;
    let datetime_xfs = parse_xlsx_styles(&mut zip, &mut index, config, base_dir, &rels_map)?;

    let sheet_headers: Vec<(String, String)> = workbook_sheets
        .iter()
        .map(|s| (s.name.clone(), s.state.clone()))
        .collect();
    let has_eligible = filter.headers_have_eligible_sheet(&sheet_headers);

    let mut total_rows: usize = 0;
    let mut total_cell_budget: usize = 0;
    let mut parsed_sheets = Vec::with_capacity(workbook_sheets.len());

    for extra_path in extra_worksheet_paths {
        let bytes = index.read_entry_bytes(&mut zip, &extra_path, config, false)?;
        let ws = parse_xlsx_worksheet_xml(
            &bytes,
            &shared_strings,
            &datetime_xfs,
            config.max_cells,
            &extra_path,
        )?;
        let merge_area: usize = ws.merges.iter().map(|m| m.area()).sum();
        total_cell_budget = total_cell_budget
            .saturating_add(ws.cell_nodes)
            .saturating_add(merge_area);
        if total_cell_budget > config.max_cells {
            return Err(InternalError::limit(
                "max_cells",
                "Превышен лимит ячеек Excel.",
                !has_eligible,
            ));
        }
    }

    for sheet in workbook_sheets {
        if !sheet.is_worksheet {
            parsed_sheets.push(ParsedSheet {
                name: sheet.name,
                state: sheet.state,
                values: BTreeMap::new(),
                merges: Vec::new(),
                formulas: BTreeMap::new(),
                cell_types: BTreeMap::new(),
            });
            continue;
        }

        let bytes = index.read_entry_bytes(&mut zip, &sheet.path, config, false)?;
        let ws = parse_xlsx_worksheet_xml(
            &bytes,
            &shared_strings,
            &datetime_xfs,
            config.max_cells,
            &sheet.path,
        )?;

        total_rows = total_rows.saturating_add(ws.total_rows);
        if total_rows > config.max_rows {
            return Err(InternalError::limit(
                "max_rows",
                format!("Превышен лимит строк ({total_rows} > {}).", config.max_rows),
                !has_eligible,
            ));
        }

        let merge_area: usize = ws.merges.iter().map(|m| m.area()).sum();
        total_cell_budget = total_cell_budget
            .saturating_add(ws.cell_nodes)
            .saturating_add(merge_area);
        if total_cell_budget > config.max_cells {
            return Err(InternalError::limit(
                "max_cells",
                format!(
                    "Превышен бюджет ячеек ({total_cell_budget} > {}).",
                    config.max_cells
                ),
                !has_eligible,
            ));
        }

        parsed_sheets.push(ParsedSheet {
            name: sheet.name,
            state: sheet.state,
            values: ws.values,
            merges: ws.merges,
            formulas: ws.formulas,
            cell_types: ws.cell_types,
        });
    }

    Ok(parsed_sheets)
}

fn parse_xlsx_shared_strings<R: Read + Seek>(
    zip: &mut ZipArchive<R>,
    index: &mut ZipPreflightIndex,
    config: &ExcelPrepareConfig,
    base_dir: &str,
    rels: &HashMap<String, RelationshipTarget>,
) -> std::result::Result<Vec<String>, InternalError> {
    let target = rels
        .values()
        .find(|r| r.rel_type.ends_with("/sharedStrings"))
        .and_then(|r| {
            if r.external {
                None
            } else {
                resolve_zip_relative_target(base_dir, &r.target)
            }
        })
        .unwrap_or_else(|| {
            if base_dir.is_empty() {
                "sharedStrings.xml".to_owned()
            } else {
                format!("{base_dir}/sharedStrings.xml")
            }
        });

    let Some(actual) = index.actual_name(&target).map(str::to_owned) else {
        return Ok(Vec::new());
    };

    let bytes = index.read_entry_bytes(zip, &actual, config, false)?;
    let xml = decode_xml_to_utf8(&bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    reader.config_mut().trim_text(false);

    let mut strings = Vec::new();
    let mut buf = Vec::new();
    let mut in_si = false;
    let mut in_t = false;
    let mut phonetic_depth: usize = 0;
    let mut current = String::new();

    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::Start(ref e)) => match e.local_name().as_ref() {
                "si" => {
                    in_si = true;
                    current.clear();
                    phonetic_depth = 0;
                }
                "rPh" if in_si => {
                    phonetic_depth += 1;
                }
                "t" if in_si && phonetic_depth == 0 => {
                    in_t = true;
                }
                _ => {}
            },
            Ok(Event::Empty(ref e)) => {
                if e.local_name().as_ref() == "si" {
                    strings.push(String::new());
                }
            }
            Ok(Event::Text(ref t)) if in_si && in_t && phonetic_depth == 0 => {
                current.push_str(&t.xml10_content());
            }
            Ok(Event::CData(ref t)) if in_si && in_t && phonetic_depth == 0 => {
                current.push_str(&t.xml10_content());
            }
            Ok(Event::GeneralRef(ref r)) if in_si && in_t && phonetic_depth == 0 => {
                if let Some(ch) = resolve_xml_entity(r)? {
                    current.push(ch);
                }
            }
            Ok(Event::End(ref e)) => match e.local_name().as_ref() {
                "t" => in_t = false,
                "rPh" => phonetic_depth = phonetic_depth.saturating_sub(1),
                "si" if in_si => {
                    strings.push(decode_ooxml_escapes(&current));
                    current.clear();
                    in_si = false;
                    in_t = false;
                }
                _ => {}
            },
            Ok(Event::Eof) => break,
            Err(err) => {
                return Err(InternalError::corrupt(
                    "malformed_shared_strings",
                    format!("Ошибка разбора sharedStrings.xml: {err}"),
                ));
            }
            _ => {}
        }
        buf.clear();
    }

    Ok(strings)
}

/// Decodes OOXML `_xHHHH_` escapes (e.g. `Кабель_x000D_\nВВГ`) exactly like PhpSpreadsheet
/// `StringHelper::controlCharacterOOXML2PHP`, so the Rust and PHP grids stay identical.
fn decode_ooxml_escapes(text: &str) -> String {
    static PATTERN: std::sync::LazyLock<regex::Regex> = std::sync::LazyLock::new(|| {
        regex::Regex::new(r"_x([0-9A-F]{4})_(?:_x(D[CDEF][0-9A-F]{2})_)?").unwrap()
    });
    if !text.contains("_x") {
        return text.to_owned();
    }
    PATTERN
        .replace_all(text, |caps: &regex::Captures<'_>| {
            let hex = |s: &str| u32::from_str_radix(s, 16).unwrap_or(0xFFFD);
            let high = hex(&caps[1]);
            let as_char = |v: u32| char::from_u32(v).unwrap_or('\u{FFFD}');
            let Some(low) = caps.get(2).map(|m| hex(m.as_str())) else {
                return if (0xD800..=0xDFFF).contains(&high) {
                    "\u{FFFD}".to_owned()
                } else {
                    as_char(high).to_string()
                };
            };
            if (0xDC00..=0xDFFF).contains(&high) {
                "\u{FFFD}".to_owned()
            } else if !(0xD800..=0xDBFF).contains(&high) {
                format!("{}\u{FFFD}", as_char(high))
            } else {
                as_char(0x10000 + (high - 0xD800) * 0x400 + (low - 0xDC00)).to_string()
            }
        })
        .into_owned()
}

fn resolve_xml_entity(r: &BytesRef<'_>) -> std::result::Result<Option<char>, InternalError> {
    match &**r {
        "amp" => Ok(Some('&')),
        "lt" => Ok(Some('<')),
        "gt" => Ok(Some('>')),
        "quot" => Ok(Some('"')),
        "apos" => Ok(Some('\'')),
        _ => r.resolve_char_ref().map_err(|err| {
            InternalError::corrupt(
                "bad_char_ref",
                format!("Ошибка символьной ссылки XML: {err}"),
            )
        }),
    }
}

fn parse_xlsx_styles<R: Read + Seek>(
    zip: &mut ZipArchive<R>,
    index: &mut ZipPreflightIndex,
    config: &ExcelPrepareConfig,
    base_dir: &str,
    rels: &HashMap<String, RelationshipTarget>,
) -> std::result::Result<Vec<bool>, InternalError> {
    let target = rels
        .values()
        .find(|r| r.rel_type.ends_with("/styles"))
        .and_then(|r| {
            if r.external {
                None
            } else {
                resolve_zip_relative_target(base_dir, &r.target)
            }
        })
        .unwrap_or_else(|| {
            if base_dir.is_empty() {
                "styles.xml".to_owned()
            } else {
                format!("{base_dir}/styles.xml")
            }
        });

    let Some(actual) = index.actual_name(&target).map(str::to_owned) else {
        return Ok(Vec::new());
    };

    let bytes = index.read_entry_bytes(zip, &actual, config, false)?;
    let xml = decode_xml_to_utf8(&bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    let mut buf = Vec::new();
    let mut custom_num_fmts: HashMap<u32, String> = HashMap::new();
    let mut cell_xf_num_fmt_ids: Vec<u32> = Vec::new();
    let mut in_cell_xfs = false;

    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::Start(ref e)) => match e.local_name().as_ref() {
                "cellXfs" => in_cell_xfs = true,
                "numFmt" => {
                    if let (Some(id_s), Some(code)) = (
                        attr_by_local_name(e, "numFmtId")?,
                        attr_by_local_name(e, "formatCode")?,
                    ) && let Ok(id) = id_s.parse::<u32>()
                    {
                        custom_num_fmts.insert(id, code);
                    }
                }
                "xf" if in_cell_xfs => {
                    let num_fmt_id = attr_by_local_name(e, "numFmtId")?
                        .and_then(|v| v.parse::<u32>().ok())
                        .unwrap_or(0);
                    cell_xf_num_fmt_ids.push(num_fmt_id);
                }
                _ => {}
            },
            Ok(Event::Empty(ref e)) => match e.local_name().as_ref() {
                "numFmt" => {
                    if let (Some(id_s), Some(code)) = (
                        attr_by_local_name(e, "numFmtId")?,
                        attr_by_local_name(e, "formatCode")?,
                    ) && let Ok(id) = id_s.parse::<u32>()
                    {
                        custom_num_fmts.insert(id, code);
                    }
                }
                "xf" if in_cell_xfs => {
                    let num_fmt_id = attr_by_local_name(e, "numFmtId")?
                        .and_then(|v| v.parse::<u32>().ok())
                        .unwrap_or(0);
                    cell_xf_num_fmt_ids.push(num_fmt_id);
                }
                _ => {}
            },
            Ok(Event::End(ref e)) if e.local_name().as_ref() == "cellXfs" => {
                in_cell_xfs = false;
            }
            Ok(Event::Eof) => break,
            Err(_) => break,
            _ => {}
        }
        buf.clear();
    }

    let is_datetime = cell_xf_num_fmt_ids
        .into_iter()
        .map(|id| is_excel_datetime_num_fmt(id, custom_num_fmts.get(&id).map(String::as_str)))
        .collect();

    Ok(is_datetime)
}

fn is_excel_datetime_num_fmt(num_fmt_id: u32, format_code: Option<&str>) -> bool {
    if matches!(num_fmt_id, 14..=22 | 45..=47) {
        return true;
    }
    let Some(code) = format_code else {
        return false;
    };
    is_datetime_format_code(code)
}

/// Mirrors PhpOffice\PhpSpreadsheet\Shared\Date::isDateTimeFormatCode().
fn is_datetime_format_code(raw_code: &str) -> bool {
    if raw_code.eq_ignore_ascii_case("General") {
        return false;
    }
    let upper = raw_code.to_ascii_uppercase();
    if upper.contains("0E+")
        || upper.contains("0E-")
        || upper.contains("#E+")
        || upper.contains("#E-")
    {
        return false;
    }
    if raw_code.starts_with('_') || raw_code.starts_with("0 ") || raw_code.contains("-00000") {
        return false;
    }
    let mut in_quotes = false;
    let mut in_brackets = false;
    for ch in raw_code.chars() {
        match ch {
            '"' => in_quotes = !in_quotes,
            '[' if !in_quotes => in_brackets = true,
            ']' if !in_quotes && in_brackets => in_brackets = false,
            _ if !in_quotes && !in_brackets => {
                if matches!(
                    ch,
                    'e' | 'E' | 'y' | 'Y' | 'm' | 'M' | 'd' | 'D' | 'h' | 'H' | 's' | 'S'
                ) {
                    return true;
                }
            }
            _ => {}
        }
    }
    false
}

struct ParsedWorksheetXml {
    total_rows: usize,
    cell_nodes: usize,
    values: BTreeMap<(u32, u32), String>,
    merges: Vec<MergeRange>,
    formulas: BTreeMap<(u32, u32), String>,
    cell_types: BTreeMap<(u32, u32), &'static str>,
}

fn parse_xlsx_worksheet_xml(
    bytes: &[u8],
    shared_strings: &[String],
    datetime_xfs: &[bool],
    max_cells: usize,
    sheet_path: &str,
) -> std::result::Result<ParsedWorksheetXml, InternalError> {
    let xml = decode_xml_to_utf8(bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    reader.config_mut().trim_text(false);

    let mut total_rows: usize = 0;
    let mut cell_nodes: usize = 0;
    let mut value_bytes: usize = 0;
    let mut values: BTreeMap<(u32, u32), String> = BTreeMap::new();
    let mut merges: Vec<MergeRange> = Vec::new();
    let mut formulas: BTreeMap<(u32, u32), String> = BTreeMap::new();
    let mut cell_types: BTreeMap<(u32, u32), &'static str> = BTreeMap::new();

    let mut current_row: u32 = 0;
    let mut current_col: u32 = 0;
    let mut active_coord: Option<(u32, u32)> = None;
    let mut active_type = String::new();
    let mut active_style_idx: Option<usize> = None;
    let mut in_v = false;
    let mut in_is = false;
    let mut in_is_t = false;
    let mut in_is_phonetic: usize = 0;
    let mut in_f = false;
    let mut v_buf = String::new();
    let mut is_buf = String::new();
    let mut f_buf = String::new();
    let mut buf = Vec::new();

    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::Start(ref e)) => match e.local_name().as_ref() {
                "row" => {
                    if let Some(r_attr) = attr_by_local_name(e, "r")?
                        && let Ok(r_num) = r_attr.parse::<u32>()
                        && r_num > 0
                    {
                        current_row = r_num;
                    } else {
                        current_row = current_row.saturating_add(1);
                    }
                    total_rows = total_rows.max(current_row as usize);
                    current_col = 0;
                }
                "c" => {
                    cell_nodes += 1;
                    if cell_nodes > max_cells {
                        return Err(InternalError::limit(
                            "max_cells",
                            format!("Превышен лимит ячеек на листе {sheet_path}."),
                            false,
                        ));
                    }
                    let coord = match attr_by_local_name(e, "r")? {
                        Some(ref_str) if !ref_str.is_empty() => {
                            let (r, c) = parse_a1_coord(&ref_str).map_err(|_| {
                                InternalError::corrupt(
                                    "bad_cell_ref",
                                    format!("Некорректная координата ячейки '{ref_str}'."),
                                )
                            })?;
                            current_col = c;
                            (r, c)
                        }
                        _ => {
                            current_col = current_col.saturating_add(1);
                            (current_row, current_col)
                        }
                    };
                    active_coord = Some(coord);
                    active_type = attr_by_local_name(e, "t")?.unwrap_or_default();
                    active_style_idx =
                        attr_by_local_name(e, "s")?.and_then(|s| s.parse::<usize>().ok());
                    in_v = false;
                    in_is = false;
                    in_is_t = false;
                    in_is_phonetic = 0;
                    in_f = false;
                    v_buf.clear();
                    is_buf.clear();
                    f_buf.clear();
                }
                "v" if active_coord.is_some() => {
                    in_v = true;
                    v_buf.clear();
                }
                "is" if active_coord.is_some() => {
                    in_is = true;
                    in_is_t = false;
                    in_is_phonetic = 0;
                    is_buf.clear();
                }
                "rPh" if in_is => {
                    in_is_phonetic += 1;
                }
                "t" if in_is && in_is_phonetic == 0 => {
                    in_is_t = true;
                }
                "f" if active_coord.is_some() => {
                    in_f = true;
                    f_buf.clear();
                }
                "mergeCell" => {
                    if let Some(ref_str) = attr_by_local_name(e, "ref")? {
                        let range = parse_a1_range(&ref_str)?;
                        merges.push(range);
                    }
                }
                _ => {}
            },
            Ok(Event::Empty(ref e)) => match e.local_name().as_ref() {
                "row" => {
                    if let Some(r_attr) = attr_by_local_name(e, "r")?
                        && let Ok(r_num) = r_attr.parse::<u32>()
                        && r_num > 0
                    {
                        current_row = r_num;
                    } else {
                        current_row = current_row.saturating_add(1);
                    }
                    total_rows = total_rows.max(current_row as usize);
                    current_col = 0;
                }
                "c" => {
                    cell_nodes += 1;
                    if cell_nodes > max_cells {
                        return Err(InternalError::limit(
                            "max_cells",
                            format!("Превышен лимит ячеек на листе {sheet_path}."),
                            false,
                        ));
                    }
                    if let Some(ref_str) = attr_by_local_name(e, "r")?
                        && let Ok((_, c)) = parse_a1_coord(&ref_str)
                    {
                        current_col = c;
                    } else {
                        current_col = current_col.saturating_add(1);
                    }
                }
                "mergeCell" => {
                    if let Some(ref_str) = attr_by_local_name(e, "ref")? {
                        let range = parse_a1_range(&ref_str)?;
                        merges.push(range);
                    }
                }
                _ => {}
            },
            Ok(Event::Text(ref t)) => {
                if in_v {
                    v_buf.push_str(&t.xml10_content());
                } else if in_is && in_is_t && in_is_phonetic == 0 {
                    is_buf.push_str(&t.xml10_content());
                } else if in_f {
                    f_buf.push_str(&t.xml10_content());
                }
            }
            Ok(Event::CData(ref t)) => {
                if in_v {
                    v_buf.push_str(&t.xml10_content());
                } else if in_is && in_is_t && in_is_phonetic == 0 {
                    is_buf.push_str(&t.xml10_content());
                } else if in_f {
                    f_buf.push_str(&t.xml10_content());
                }
            }
            Ok(Event::GeneralRef(ref r)) => {
                if (in_v || (in_is && in_is_t && in_is_phonetic == 0) || in_f)
                    && let Some(ch) = resolve_xml_entity(r)?
                {
                    if in_v {
                        v_buf.push(ch);
                    } else if in_is && in_is_t && in_is_phonetic == 0 {
                        is_buf.push(ch);
                    } else if in_f {
                        f_buf.push(ch);
                    }
                }
            }
            Ok(Event::End(ref e)) => match e.local_name().as_ref() {
                "v" => in_v = false,
                "t" if in_is => in_is_t = false,
                "rPh" if in_is => in_is_phonetic = in_is_phonetic.saturating_sub(1),
                "is" => in_is = false,
                "f" => {
                    if in_f && let Some(coord) = active_coord {
                        let trimmed_f = f_buf.trim();
                        if !trimmed_f.is_empty() {
                            let formula = if trimmed_f.starts_with('=') {
                                trimmed_f.to_owned()
                            } else {
                                format!("={trimmed_f}")
                            };
                            formulas.insert(coord, formula);
                        }
                    }
                    in_f = false;
                }
                "c" => {
                    if let Some(coord) = active_coord.take() {
                        let resolved = resolve_xlsx_cell_value(
                            &active_type,
                            &v_buf,
                            &is_buf,
                            active_style_idx,
                            shared_strings,
                            datetime_xfs,
                        );
                        if let Some((val, ctype)) = resolved
                            && !val.is_empty()
                        {
                            // Shared strings are cloned per referencing cell: bound the bytes.
                            value_bytes = value_bytes.saturating_add(val.len());
                            if value_bytes > MAX_SHEET_VALUE_BYTES {
                                return Err(InternalError::limit(
                                    "max_text_bytes",
                                    format!(
                                        "Превышен лимит объёма значений на листе {sheet_path}."
                                    ),
                                    false,
                                ));
                            }
                            values.insert(coord, val);
                            cell_types.insert(coord, ctype);
                        }
                    }
                    active_type.clear();
                    active_style_idx = None;
                }
                _ => {}
            },
            Ok(Event::Eof) => break,
            Err(err) => {
                return Err(InternalError::corrupt(
                    "malformed_worksheet_xml",
                    format!("Ошибка разбора листа {sheet_path}: {err}"),
                ));
            }
            _ => {}
        }
        buf.clear();
    }

    Ok(ParsedWorksheetXml {
        total_rows,
        cell_nodes,
        values,
        merges,
        formulas,
        cell_types,
    })
}

fn resolve_xlsx_cell_value(
    cell_type: &str,
    v_raw: &str,
    is_raw: &str,
    style_idx: Option<usize>,
    shared_strings: &[String],
    datetime_xfs: &[bool],
) -> Option<(String, &'static str)> {
    match cell_type {
        "s" => {
            let idx = v_raw.trim().parse::<usize>().ok()?;
            let text = shared_strings.get(idx)?.trim().to_owned();
            (!text.is_empty()).then_some((text, "s"))
        }
        "inlineStr" => {
            let text = decode_ooxml_escapes(is_raw).trim().to_owned();
            (!text.is_empty()).then_some((text, "s"))
        }
        "str" => {
            let text = v_raw.trim().to_owned();
            (!text.is_empty()).then_some((text, "s"))
        }
        "d" => {
            let text = v_raw.trim().to_owned();
            (!text.is_empty()).then_some((text, "d"))
        }
        "b" => {
            let trimmed = v_raw.trim();
            if trimmed == "1" || trimmed.eq_ignore_ascii_case("true") {
                Some(("1".to_owned(), "b"))
            } else if trimmed == "0" || trimmed.eq_ignore_ascii_case("false") {
                Some(("0".to_owned(), "b"))
            } else {
                None
            }
        }
        "e" => {
            let text = v_raw.trim().to_owned();
            (!text.is_empty()).then_some((text, "e"))
        }
        "" | "n" => {
            let trimmed = v_raw.trim();
            if trimmed.is_empty() {
                return None;
            }
            let is_dt = style_idx
                .and_then(|idx| datetime_xfs.get(idx).copied())
                .unwrap_or(false);
            if is_dt
                && let Ok(num) = trimmed.parse::<f64>()
                && num.is_finite()
            {
                return Some((format_php_float(num), "d"));
            }
            if let Some(normalized) = normalize_decimal(trimmed, true, 50) {
                Some((normalized, "n"))
            } else if let Ok(num) = trimmed.parse::<f64>()
                && num.is_finite()
            {
                Some((format_php_float(num), "n"))
            } else {
                Some((trimmed.to_owned(), "s"))
            }
        }
        _ => {
            let text = v_raw.trim().to_owned();
            (!text.is_empty()).then_some((text, "s"))
        }
    }
}

fn parse_a1_coord(cell_ref: &str) -> Result<(u32, u32), InternalError> {
    let clean = cell_ref.trim();
    let mut col: u32 = 0;
    let mut digits_start = None;
    for (idx, b) in clean.bytes().enumerate() {
        if b == b'$' {
            continue;
        }
        if b.is_ascii_alphabetic() {
            let letter = u32::from(b.to_ascii_uppercase() - b'A' + 1);
            col = col
                .checked_mul(26)
                .and_then(|c| c.checked_add(letter))
                .ok_or_else(|| {
                    InternalError::corrupt(
                        "bad_cell_coord",
                        format!("Слишком большая колонка {clean}"),
                    )
                })?;
        } else if b.is_ascii_digit() {
            digits_start = Some(idx);
            break;
        } else {
            return Err(InternalError::corrupt(
                "bad_cell_coord",
                format!("Некорректный адрес ячейки {clean}"),
            ));
        }
    }
    let Some(start) = digits_start else {
        return Err(InternalError::corrupt(
            "bad_cell_coord",
            format!("Отсутствует строка в адресе {clean}"),
        ));
    };
    let row_str: String = clean[start..].chars().filter(|&c| c != '$').collect();
    let row = row_str.parse::<u32>().map_err(|_| {
        InternalError::corrupt("bad_cell_coord", format!("Некорректная строка в {clean}"))
    })?;
    if row == 0 || col == 0 || row > MAX_XLSX_ROW || col > MAX_XLSX_COL {
        return Err(InternalError::corrupt(
            "cell_coord_out_of_bounds",
            format!("Адрес ячейки вне границ: {clean}"),
        ));
    }
    Ok((row, col))
}

fn parse_a1_range(range: &str) -> Result<MergeRange, InternalError> {
    let (start_s, end_s) = range.split_once(':').unwrap_or((range, range));
    let (sr, sc) = parse_a1_coord(start_s)?;
    let (er, ec) = parse_a1_coord(end_s)?;
    if er < sr || ec < sc {
        return Err(InternalError::corrupt(
            "reversed_merge_range",
            format!("Некорректный диапазон объединения: {range}"),
        ));
    }
    Ok(MergeRange {
        start_row: sr,
        start_col: sc,
        end_row: er,
        end_col: ec,
    })
}

fn parse_ods_container(
    file: File,
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<Vec<ParsedSheet>, InternalError> {
    let mut zip = ZipArchive::new(BufReader::new(file)).map_err(|err| {
        InternalError::corrupt(
            "invalid_zip",
            format!("Не удалось открыть ZIP-контейнер ODS: {err}"),
        )
    })?;
    let mut index = preflight_zip_archive(&mut zip, config)?;

    let mime_name = index
        .actual_name("mimetype")
        .ok_or_else(|| {
            InternalError::corrupt("ods_missing_mimetype", "Отсутствует mimetype в ODS.")
        })?
        .to_owned();
    let mime_bytes = index.read_entry_bytes(&mut zip, &mime_name, config, false)?;
    let mime_text = String::from_utf8_lossy(&mime_bytes);
    if !mime_text
        .trim()
        .starts_with("application/vnd.oasis.opendocument.spreadsheet")
    {
        return Err(InternalError::corrupt(
            "ods_invalid_mimetype",
            "Некорректный mimetype ODS-документа.",
        ));
    }

    let mut hidden_styles = HashSet::new();
    if let Some(styles_name) = index.actual_name("styles.xml").map(str::to_owned) {
        let styles_bytes = index.read_entry_bytes(&mut zip, &styles_name, config, false)?;
        collect_ods_hidden_table_styles(&styles_bytes, &mut hidden_styles)?;
    }

    let content_name = index
        .actual_name("content.xml")
        .ok_or_else(|| {
            InternalError::corrupt("ods_missing_content", "Отсутствует content.xml в ODS.")
        })?
        .to_owned();
    let content_bytes = index.read_entry_bytes(&mut zip, &content_name, config, false)?;
    collect_ods_hidden_table_styles(&content_bytes, &mut hidden_styles)?;

    parse_ods_content(&content_bytes, &hidden_styles, config, filter)
}

fn collect_ods_hidden_table_styles(
    bytes: &[u8],
    hidden_styles: &mut HashSet<String>,
) -> std::result::Result<(), InternalError> {
    let xml = decode_xml_to_utf8(bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    let mut buf = Vec::new();
    let mut current_table_style: Option<String> = None;

    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::Start(ref e)) => match e.local_name().as_ref() {
                "style" => {
                    let family = attr_by_local_name(e, "family")?;
                    let name = attr_by_local_name(e, "name")?;
                    if family.as_deref() == Some("table")
                        && let Some(style_name) = name
                        && !style_name.is_empty()
                    {
                        current_table_style = Some(style_name);
                    } else {
                        current_table_style = None;
                    }
                }
                "table-properties" => {
                    if let Some(style_name) = &current_table_style
                        && attr_by_local_name(e, "display")?.as_deref() == Some("false")
                    {
                        hidden_styles.insert(style_name.clone());
                    }
                }
                _ => {}
            },
            Ok(Event::Empty(ref e)) => {
                if e.local_name().as_ref() == "table-properties"
                    && let Some(style_name) = &current_table_style
                    && attr_by_local_name(e, "display")?.as_deref() == Some("false")
                {
                    hidden_styles.insert(style_name.clone());
                }
            }
            Ok(Event::End(ref e)) if e.local_name().as_ref() == "style" => {
                current_table_style = None;
            }
            Ok(Event::Eof) => break,
            Err(err) => {
                return Err(InternalError::corrupt(
                    "malformed_ods_styles",
                    format!("Ошибка разбора стилей ODS: {err}"),
                ));
            }
            _ => {}
        }
        buf.clear();
    }
    Ok(())
}

fn parse_ods_content(
    bytes: &[u8],
    hidden_styles: &HashSet<String>,
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<Vec<ParsedSheet>, InternalError> {
    let xml = decode_xml_to_utf8(bytes);
    let mut reader = XmlReader::from_str(xml.as_ref());
    // Even a self-closing cell may contain an office:value or a cached formula.
    reader.config_mut().expand_empty_elements = true;

    let mut sheets: Vec<ParsedSheet> = Vec::new();
    let mut total_cells_budget: usize = 0;
    let mut total_rows_info: usize = 0;

    let mut in_table = false;
    let mut cur_name = String::new();
    let mut cur_state = String::from("visible");
    let mut cur_values: BTreeMap<(u32, u32), String> = BTreeMap::new();
    let mut cur_merges: Vec<MergeRange> = Vec::new();
    let mut cur_formulas: BTreeMap<(u32, u32), String> = BTreeMap::new();
    let mut cur_types: BTreeMap<(u32, u32), &'static str> = BTreeMap::new();
    let mut cur_sheet_info_rows: u32 = 0;
    let mut cur_value_bytes: usize = 0;

    let mut row_index: u32 = 0;
    let mut row_repeat: u32 = 1;
    let mut col_index: u32 = 0;

    let mut in_cell = false;
    let mut cell_start_col: u32 = 0;
    let mut cell_col_repeat: u32 = 1;
    let mut cell_value_type: Option<String> = None;
    let mut cell_raw_value: Option<String> = None;
    let mut cell_date_value: Option<String> = None;
    let mut cell_time_value: Option<String> = None;
    let mut cell_bool_value: Option<String> = None;
    let mut cell_formula: Option<String> = None;
    let mut cell_col_span: u32 = 1;
    let mut cell_row_span: u32 = 1;

    let mut in_p = false;
    let mut p_count: usize = 0;
    let mut cell_text = String::new();
    let mut annotation_depth: usize = 0;
    let mut buf = Vec::new();

    loop {
        match reader.read_event_into(&mut buf) {
            Ok(Event::Start(ref e)) => match e.local_name().as_ref() {
                "table" => {
                    in_table = true;
                    cur_name = attr_by_local_name(e, "name")?.unwrap_or_default();
                    let style_name = attr_by_local_name(e, "style-name")?;
                    let is_hidden = style_name
                        .as_deref()
                        .is_some_and(|s| hidden_styles.contains(s));
                    cur_state = if is_hidden { "hidden" } else { "visible" }.to_owned();
                    cur_values.clear();
                    cur_merges.clear();
                    cur_formulas.clear();
                    cur_types.clear();
                    cur_sheet_info_rows = 0;
                    cur_value_bytes = 0;
                    row_index = 0;
                    row_repeat = 1;
                    col_index = 0;
                }
                "table-row" if in_table => {
                    row_repeat = attr_by_local_name(e, "number-rows-repeated")?
                        .and_then(|s| s.parse::<u32>().ok())
                        .unwrap_or(1)
                        .max(1);
                    row_index = row_index.saturating_add(1);
                    col_index = 0;
                }
                "table-cell" | "covered-table-cell" if in_table => {
                    let is_covered = e.local_name().as_ref() == "covered-table-cell";
                    cell_col_repeat = attr_by_local_name(e, "number-columns-repeated")?
                        .and_then(|s| s.parse::<u32>().ok())
                        .unwrap_or(1)
                        .max(1);
                    // The cell budget is charged only when values are materialised
                    // (End `table-cell`): LibreOffice routinely writes a styled tail
                    // `rows-repeated=1048553 x columns-repeated=1024` with no data.

                    cell_start_col = col_index.saturating_add(1);
                    if !is_covered {
                        in_cell = true;
                        cell_value_type = attr_by_local_name(e, "value-type")?;
                        cell_raw_value = attr_by_local_name(e, "value")?;
                        cell_date_value = attr_by_local_name(e, "date-value")?;
                        cell_time_value = attr_by_local_name(e, "time-value")?;
                        cell_bool_value = attr_by_local_name(e, "boolean-value")?;
                        cell_formula = attr_by_local_name(e, "formula")?;
                        cell_col_span = attr_by_local_name(e, "number-columns-spanned")?
                            .and_then(|s| s.parse::<u32>().ok())
                            .unwrap_or(1)
                            .max(1);
                        cell_row_span = attr_by_local_name(e, "number-rows-spanned")?
                            .and_then(|s| s.parse::<u32>().ok())
                            .unwrap_or(1)
                            .max(1);
                        cell_text.clear();
                        p_count = 0;
                        annotation_depth = 0;
                    }
                    col_index = col_index.saturating_add(cell_col_repeat);
                }
                "annotation" if in_cell => {
                    annotation_depth += 1;
                }
                "p" if in_cell && annotation_depth == 0 => {
                    if p_count > 0 {
                        cell_text.push('\n');
                    }
                    p_count += 1;
                    in_p = true;
                }
                "s" if in_cell && in_p && annotation_depth == 0 => {
                    let count = attr_by_local_name(e, "c")?
                        .and_then(|s| s.parse::<usize>().ok())
                        .unwrap_or(1)
                        .min(32_767);
                    for _ in 0..count {
                        cell_text.push(' ');
                    }
                }
                "tab" if in_cell && in_p && annotation_depth == 0 => {
                    cell_text.push('\t');
                }
                "line-break" if in_cell && in_p && annotation_depth == 0 => {
                    cell_text.push('\n');
                }
                _ => {}
            },
            Ok(Event::Text(ref t)) if in_cell && in_p && annotation_depth == 0 => {
                cell_text.push_str(&t.xml10_content());
            }
            Ok(Event::CData(ref t)) if in_cell && in_p && annotation_depth == 0 => {
                cell_text.push_str(&t.xml10_content());
            }
            Ok(Event::GeneralRef(ref r)) if in_cell && in_p && annotation_depth == 0 => {
                if let Some(ch) = resolve_xml_entity(r)? {
                    cell_text.push(ch);
                }
            }
            Ok(Event::End(ref e)) => match e.local_name().as_ref() {
                "annotation" if in_cell => {
                    annotation_depth = annotation_depth.saturating_sub(1);
                }
                "p" if in_cell && annotation_depth == 0 => {
                    in_p = false;
                }
                "table-cell" if in_cell => {
                    in_cell = false;
                    in_p = false;

                    if (cell_col_span > 1 || cell_row_span > 1)
                        && cell_col_repeat == 1
                        && row_repeat == 1
                    {
                        let end_row = row_index.saturating_add(cell_row_span - 1);
                        let end_col = cell_start_col.saturating_add(cell_col_span - 1);
                        let merge = MergeRange {
                            start_row: row_index,
                            start_col: cell_start_col,
                            end_row,
                            end_col,
                        };
                        total_cells_budget = total_cells_budget.saturating_add(merge.area());
                        if total_cells_budget > config.max_cells {
                            return Err(InternalError::limit(
                                "max_cells",
                                "Превышен бюджет merge-ячеек ODS.",
                                false,
                            ));
                        }
                        cur_merges.push(merge);
                    }

                    {
                        let formula_norm = cell_formula.as_deref().map(normalize_ods_formula);
                        let resolved = resolve_ods_cell_value(
                            cell_value_type.as_deref(),
                            cell_raw_value.as_deref(),
                            cell_date_value.as_deref(),
                            cell_time_value.as_deref(),
                            cell_bool_value.as_deref(),
                            cell_formula.is_some(),
                            &cell_text,
                        )
                        .filter(|(val, _)| !val.is_empty());
                        if resolved.is_some() || formula_norm.is_some() {
                            // Never silently omit a repeated non-empty range.
                            if row_repeat > MAX_ODS_REPEAT_EXPAND
                                || cell_col_repeat > MAX_ODS_REPEAT_EXPAND
                                || row_index.checked_add(row_repeat - 1).is_none()
                                || cell_start_col.checked_add(cell_col_repeat - 1).is_none()
                            {
                                return Err(InternalError::limit(
                                    "max_cells",
                                    "Превышен лимит повторения ячеек ODS.",
                                    false,
                                ));
                            }
                            let copies = row_repeat as usize * cell_col_repeat as usize;
                            total_cells_budget = total_cells_budget.saturating_add(copies);
                            if total_cells_budget > config.max_cells {
                                return Err(InternalError::limit(
                                    "max_cells",
                                    "Превышен лимит ячеек ODS.",
                                    false,
                                ));
                            }
                            let cell_bytes = resolved.as_ref().map_or(0, |(v, _)| v.len())
                                + formula_norm.as_ref().map_or(0, String::len);
                            cur_value_bytes =
                                cur_value_bytes.saturating_add(cell_bytes.saturating_mul(copies));
                            if cur_value_bytes > MAX_SHEET_VALUE_BYTES {
                                return Err(InternalError::limit(
                                    "max_text_bytes",
                                    "Превышен лимит объёма значений листа ODS.",
                                    false,
                                ));
                            }
                            cur_sheet_info_rows =
                                cur_sheet_info_rows.max(row_index.saturating_add(row_repeat - 1));
                        }
                        if let Some((val, ctype)) = resolved {
                            for r_off in 0..row_repeat {
                                for c_off in 0..cell_col_repeat {
                                    let coord = (row_index + r_off, cell_start_col + c_off);
                                    cur_values.insert(coord, val.clone());
                                    cur_types.insert(coord, ctype);
                                    if let Some(ref f) = formula_norm {
                                        cur_formulas.insert(coord, f.clone());
                                    }
                                }
                            }
                        } else if let Some(f) = formula_norm {
                            for r_off in 0..row_repeat {
                                for c_off in 0..cell_col_repeat {
                                    cur_formulas.insert(
                                        (row_index + r_off, cell_start_col + c_off),
                                        f.clone(),
                                    );
                                }
                            }
                        }
                    }
                }
                "table-row" if in_table => {
                    row_index = row_index.saturating_add(row_repeat.saturating_sub(1));
                    row_repeat = 1;
                }
                "table" if in_table => {
                    in_table = false;
                    total_rows_info = total_rows_info.saturating_add(cur_sheet_info_rows as usize);
                    if !cur_name.is_empty() {
                        sheets.push(ParsedSheet {
                            name: std::mem::take(&mut cur_name),
                            state: std::mem::take(&mut cur_state),
                            values: std::mem::take(&mut cur_values),
                            merges: std::mem::take(&mut cur_merges),
                            formulas: std::mem::take(&mut cur_formulas),
                            cell_types: std::mem::take(&mut cur_types),
                        });
                    }
                }
                _ => {}
            },
            Ok(Event::Eof) => break,
            Err(err) => {
                return Err(InternalError::corrupt(
                    "malformed_ods_content",
                    format!("Ошибка разбора content.xml ODS: {err}"),
                ));
            }
            _ => {}
        }
        if cell_text.len() > MAX_ODS_CELL_TEXT_BYTES {
            return Err(InternalError::limit(
                "max_text_bytes",
                "Превышен лимит текста ячейки ODS.",
                false,
            ));
        }
        buf.clear();
    }

    let headers: Vec<(String, String)> = sheets
        .iter()
        .map(|s| (s.name.clone(), s.state.clone()))
        .collect();
    if total_rows_info > config.max_rows {
        return Err(InternalError::limit(
            "max_rows",
            format!(
                "Превышен лимит строк ODS ({total_rows_info} > {}).",
                config.max_rows
            ),
            !filter.headers_have_eligible_sheet(&headers),
        ));
    }

    Ok(sheets)
}

fn normalize_ods_formula(raw: &str) -> String {
    let stripped = raw.split_once(":=").map_or(raw, |(_, rhs)| rhs).trim();
    if stripped.starts_with('=') {
        stripped.to_owned()
    } else {
        format!("={stripped}")
    }
}

fn resolve_ods_cell_value(
    value_type: Option<&str>,
    raw_value: Option<&str>,
    date_value: Option<&str>,
    time_value: Option<&str>,
    bool_value: Option<&str>,
    has_formula: bool,
    text: &str,
) -> Option<(String, &'static str)> {
    match value_type {
        Some("float" | "currency" | "percentage") => {
            if let Some(raw) = raw_value {
                let trimmed = raw.trim();
                if !has_formula
                    && is_raw_numeric_literal(trimmed)
                    && let Some(norm) = normalize_decimal(trimmed, true, 50)
                {
                    return Some((norm, "n"));
                }
                if let Ok(num) = trimmed.parse::<f64>()
                    && num.is_finite()
                {
                    return Some((format_php_float(num), "n"));
                }
            }
            let t = text.trim();
            (!t.is_empty()).then(|| (t.to_owned(), "s"))
        }
        Some("boolean") => {
            let b = bool_value.is_some_and(|v| v.trim().eq_ignore_ascii_case("true"));
            Some((if b { "1" } else { "0" }.to_owned(), "b"))
        }
        Some("date") => {
            if let Some(d) = date_value
                && let Some(serial) = iso_date_to_excel_serial(d.trim())
            {
                return Some((format_php_float(serial), "d"));
            }
            let t = text.trim();
            (!t.is_empty()).then(|| (t.to_owned(), "d"))
        }
        Some("time") => {
            if let Some(tm) = time_value
                && let Some(serial) = ods_duration_to_excel_serial(tm.trim())
            {
                return Some((format_php_float(serial), "d"));
            }
            let t = text.trim();
            (!t.is_empty()).then(|| (t.to_owned(), "d"))
        }
        Some(_) => {
            let t = text.trim();
            (!t.is_empty()).then(|| (t.to_owned(), "s"))
        }
        None => None,
    }
}

fn iso_date_to_excel_serial(raw: &str) -> Option<f64> {
    let (date_part, time_part) = raw.split_once('T').unwrap_or((raw, ""));
    let mut parts = date_part.split('-');
    let year: i64 = parts.next()?.parse().ok()?;
    let month: u32 = parts.next()?.parse().ok()?;
    let day: u32 = parts.next()?.parse().ok()?;
    if parts.next().is_some() || !(1..=12).contains(&month) || !(1..=31).contains(&day) {
        return None;
    }

    let time_frac = if time_part.is_empty() {
        0.0
    } else {
        let time_clean = time_part.split(['+', '-', 'Z']).next().unwrap_or(time_part);
        let mut tparts = time_clean.split(':');
        let h: f64 = tparts.next()?.parse().ok()?;
        let m: f64 = tparts.next().unwrap_or("0").parse().ok()?;
        let s: f64 = tparts.next().unwrap_or("0").parse().ok()?;
        (h * 3600.0 + m * 60.0 + s) / 86_400.0
    };

    let days_date = days_from_civil(year, month, day);
    let days_epoch_1900 = days_from_civil(1900, 1, 1);
    let mut excel_days = (days_date - days_epoch_1900) + 1;
    if excel_days >= 60 {
        excel_days += 1;
    }
    Some(excel_days as f64 + time_frac)
}

fn days_from_civil(y: i64, m: u32, d: u32) -> i64 {
    let y = y - i64::from(m <= 2);
    let era = if y >= 0 { y } else { y - 399 } / 400;
    let yoe = (y - era * 400) as u64;
    let m = m as u64;
    let d = d as u64;
    let doy = (153 * (if m > 2 { m - 3 } else { m + 9 }) + 2) / 5 + d - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    era * 146_097 + (doe as i64) - 719_468
}

fn ods_duration_to_excel_serial(raw: &str) -> Option<f64> {
    let (sign, rest) = if let Some(r) = raw.strip_prefix('-') {
        (-1.0, r)
    } else {
        (1.0, raw)
    };
    let rest = rest.strip_prefix("PT")?;
    let (h_s, rest) = rest.split_once('H')?;
    let (m_s, rest) = rest.split_once('M')?;
    let s_s = rest.strip_suffix('S')?;
    let h: f64 = h_s.parse().ok()?;
    let m: f64 = m_s.parse().ok()?;
    let s: f64 = s_s.parse().ok()?;
    Some(sign * (h * 3600.0 + m * 60.0 + s) / 86_400.0)
}

fn parse_xlsb_container(
    file: File,
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<Vec<ParsedSheet>, InternalError> {
    let bytes = read_bounded_file(file, config.max_decoded_bytes.max(128 * 1024 * 1024))?;
    let headers = {
        let mut zip = ZipArchive::new(Cursor::new(bytes.as_slice())).map_err(|err| {
            InternalError::corrupt(
                "invalid_zip",
                format!("Не удалось открыть ZIP-контейнер XLSB: {err}"),
            )
        })?;
        let mut index = preflight_zip_archive(&mut zip, config)?;
        let workbook_path = resolve_workbook_entry(&index, "xl/workbook.bin")?;
        let wb_bytes = index.read_entry_bytes(&mut zip, &workbook_path, config, false)?;
        let sheets_meta = parse_xlsb_workbook_bin(&wb_bytes)?;

        let base_dir = workbook_path.rsplit_once('/').map_or("", |(d, _)| d);
        let file_name = workbook_path.rsplit('/').next().unwrap_or("workbook.bin");
        let rels_name = if base_dir.is_empty() {
            format!("_rels/{file_name}.rels")
        } else {
            format!("{base_dir}/_rels/{file_name}.rels")
        };
        if let Some(actual_rels) = index.actual_name(&rels_name).map(str::to_owned) {
            let rels_bytes = index.read_entry_bytes(&mut zip, &actual_rels, config, false)?;
            let rels = parse_relationships(&rels_bytes, &actual_rels)?;
            for (name, _, rid) in &sheets_meta {
                if !rid.is_empty() {
                    let rel = rels.get(rid).ok_or_else(|| {
                        InternalError::security(
                            "unknown_xlsb_sheet_rid",
                            format!("Неизвестный rId листа {name}: {rid}"),
                        )
                    })?;
                    if rel.external {
                        return Err(InternalError::security(
                            "external_xlsb_rel",
                            "Связь листа XLSB указывает на внешний ресурс.",
                        ));
                    }
                    let resolved =
                        resolve_zip_relative_target(base_dir, &rel.target).ok_or_else(|| {
                            InternalError::security(
                                "traversing_xlsb_rel",
                                "Путь листа XLSB выходит за пределы архива.",
                            )
                        })?;
                    if index.actual_name(&resolved).is_none() {
                        return Err(InternalError::security(
                            "missing_xlsb_sheet",
                            format!("Отсутствует файл листа XLSB {resolved}."),
                        ));
                    }
                }
            }
        }

        let headers: Vec<(String, String)> =
            sheets_meta.into_iter().map(|(n, st, _)| (n, st)).collect();
        let has_eligible = filter.headers_have_eligible_sheet(&headers);

        let ws_paths: Vec<String> = index
            .lower_to_actual
            .iter()
            .filter(|(k, _)| k.starts_with("xl/worksheets/") && k.ends_with(".bin"))
            .map(|(_, v)| v.clone())
            .collect();

        let mut total_rows: usize = 0;
        let mut cell_budget: usize = 0;
        for ws_path in ws_paths {
            let ws_bytes = index.read_entry_bytes(&mut zip, &ws_path, config, false)?;
            let (rows, cells) = preflight_xlsb_sheet_bin(
                &ws_bytes,
                config.max_rows,
                config.max_cells,
                !has_eligible,
            )?;
            total_rows = total_rows.saturating_add(rows);
            cell_budget = cell_budget.saturating_add(cells);
            if total_rows > config.max_rows {
                return Err(InternalError::limit(
                    "max_rows",
                    format!(
                        "Превышен лимит строк XLSB ({total_rows} > {}).",
                        config.max_rows
                    ),
                    !has_eligible,
                ));
            }
            if cell_budget > config.max_cells {
                return Err(InternalError::limit(
                    "max_cells",
                    format!(
                        "Превышен бюджет ячеек XLSB ({cell_budget} > {}).",
                        config.max_cells
                    ),
                    !has_eligible,
                ));
            }
        }

        headers
    };

    let mut book = Xlsb::new(Cursor::new(bytes.as_slice())).map_err(|err| {
        InternalError::corrupt(
            "calamine_xlsb_open",
            format!("Не удалось открыть книгу XLSB: {err}"),
        )
    })?;

    read_calamine_workbook(&mut book, &headers, config, filter)
}

fn parse_xlsb_workbook_bin(
    binary: &[u8],
) -> std::result::Result<Vec<(String, String, String)>, InternalError> {
    let mut pos = 0usize;
    let first_id = read_biff12_varint(binary, &mut pos, 2).ok_or_else(|| {
        InternalError::corrupt("invalid_xlsb_workbook", "Повреждён заголовок workbook.bin.")
    })?;
    let first_size = read_biff12_varint(binary, &mut pos, 4).ok_or_else(|| {
        InternalError::corrupt(
            "invalid_xlsb_workbook",
            "Повреждён размер записи workbook.bin.",
        )
    })?;
    if first_id != 0x0083 || pos.saturating_add(first_size as usize) > binary.len() {
        return Err(InternalError::corrupt(
            "invalid_xlsb_workbook",
            "Отсутствует BrtBeginBook в workbook.bin.",
        ));
    }
    pos += first_size as usize;

    let mut sheets = Vec::new();
    while pos < binary.len() {
        let rec_id = read_biff12_varint(binary, &mut pos, 2).ok_or_else(|| {
            InternalError::corrupt("invalid_xlsb_workbook", "Обрезана запись workbook.bin.")
        })?;
        let rec_size = read_biff12_varint(binary, &mut pos, 4).ok_or_else(|| {
            InternalError::corrupt(
                "invalid_xlsb_workbook",
                "Обрезан размер записи workbook.bin.",
            )
        })?;
        let size = rec_size as usize;
        let end = pos
            .checked_add(size)
            .filter(|&e| e <= binary.len())
            .ok_or_else(|| {
                InternalError::corrupt(
                    "invalid_xlsb_workbook",
                    "Некорректная длина записи workbook.bin.",
                )
            })?;
        let payload = &binary[pos..end];
        pos = end;

        if rec_id == 0x009C {
            if payload.len() < 16 {
                return Err(InternalError::corrupt(
                    "invalid_xlsb_sheet_rec",
                    "Повреждена запись BrtBundleSh.",
                ));
            }
            let state_raw = u32::from_le_bytes([payload[0], payload[1], payload[2], payload[3]]);
            let state = match state_raw {
                0 => "visible",
                1 => "hidden",
                2 => "veryHidden",
                _ => {
                    return Err(InternalError::corrupt(
                        "invalid_xlsb_sheet_state",
                        "Неизвестное состояние видимости листа XLSB.",
                    ));
                }
            };
            let rel_chars = u32::from_le_bytes([payload[8], payload[9], payload[10], payload[11]]);
            let mut offset = 12usize;
            let rid = if rel_chars != u32::MAX {
                let rel_bytes_len = (rel_chars as usize).checked_mul(2).ok_or_else(|| {
                    InternalError::corrupt("invalid_xlsb_sheet_rec", "Переполнение строки relId.")
                })?;
                if offset + rel_bytes_len > payload.len() {
                    return Err(InternalError::corrupt(
                        "invalid_xlsb_sheet_rec",
                        "Выход relId за границы BrtBundleSh.",
                    ));
                }
                let (s, _, _) = UTF_16LE.decode(&payload[offset..offset + rel_bytes_len]);
                offset += rel_bytes_len;
                s.into_owned()
            } else {
                String::new()
            };

            if offset + 4 > payload.len() {
                return Err(InternalError::corrupt(
                    "invalid_xlsb_sheet_rec",
                    "Отсутствует длина имени листа в BrtBundleSh.",
                ));
            }
            let name_chars = u32::from_le_bytes([
                payload[offset],
                payload[offset + 1],
                payload[offset + 2],
                payload[offset + 3],
            ]);
            offset += 4;
            let name_bytes_len = (name_chars as usize).checked_mul(2).ok_or_else(|| {
                InternalError::corrupt("invalid_xlsb_sheet_rec", "Переполнение имени листа XLSB.")
            })?;
            if name_chars == u32::MAX || offset + name_bytes_len > payload.len() {
                return Err(InternalError::corrupt(
                    "invalid_xlsb_sheet_rec",
                    "Выход имени листа за границы BrtBundleSh.",
                ));
            }
            let (name, _, _) = UTF_16LE.decode(&payload[offset..offset + name_bytes_len]);
            let name_owned = name.into_owned();
            if !name_owned.is_empty() {
                sheets.push((name_owned, state.to_owned(), rid));
            }
        }
    }

    Ok(sheets)
}

fn preflight_xlsb_sheet_bin(
    binary: &[u8],
    max_rows: usize,
    max_cells: usize,
    service_only: bool,
) -> std::result::Result<(usize, usize), InternalError> {
    let mut pos = 0usize;
    let mut rows: usize = 0;
    let mut cells: usize = 0;
    let mut merge_area: usize = 0;

    while pos < binary.len() {
        let Some(rec_id) = read_biff12_varint(binary, &mut pos, 2) else {
            break;
        };
        let Some(rec_size) = read_biff12_varint(binary, &mut pos, 4) else {
            break;
        };
        let size = rec_size as usize;
        if pos.saturating_add(size) > binary.len() {
            return Err(InternalError::corrupt(
                "invalid_xlsb_sheet_bin",
                "Повреждена запись BIFF12 листа.",
            ));
        }
        let payload = &binary[pos..pos + size];
        pos += size;

        match rec_id {
            0x0000 if payload.len() >= 4 => {
                let row_idx = u32::from_le_bytes([payload[0], payload[1], payload[2], payload[3]])
                    as usize
                    + 1;
                rows = rows.max(row_idx);
                if rows > max_rows {
                    return Err(InternalError::limit(
                        "max_rows",
                        "Превышен лимит строк XLSB.",
                        service_only,
                    ));
                }
            }
            0x0001..=0x0012 => {
                cells += 1;
                if cells.saturating_add(merge_area) > max_cells {
                    return Err(InternalError::limit(
                        "max_cells",
                        "Превышен лимит ячеек XLSB.",
                        service_only,
                    ));
                }
            }
            0x00B0 if payload.len() >= 16 => {
                let sr = u32::from_le_bytes([payload[0], payload[1], payload[2], payload[3]]);
                let er = u32::from_le_bytes([payload[4], payload[5], payload[6], payload[7]]);
                let sc = u32::from_le_bytes([payload[8], payload[9], payload[10], payload[11]]);
                let ec = u32::from_le_bytes([payload[12], payload[13], payload[14], payload[15]]);
                if er >= sr && ec >= sc {
                    let area = (er as usize - sr as usize + 1)
                        .saturating_mul(ec as usize - sc as usize + 1);
                    merge_area = merge_area.saturating_add(area);
                    if cells.saturating_add(merge_area) > max_cells {
                        return Err(InternalError::limit(
                            "max_cells",
                            "Превышен бюджет merge-ячеек XLSB.",
                            service_only,
                        ));
                    }
                }
            }
            _ => {}
        }
    }

    Ok((rows, cells.saturating_add(merge_area)))
}

fn read_biff12_varint(data: &[u8], pos: &mut usize, max_bytes: usize) -> Option<u32> {
    let mut val: u32 = 0;
    for shift_idx in 0..max_bytes {
        let b = *data.get(*pos)?;
        *pos += 1;
        val |= u32::from(b & 0x7F) << (7 * shift_idx);
        if (b & 0x80) == 0 {
            return Some(val);
        }
    }
    None
}

fn parse_xls_container(
    file: File,
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<Vec<ParsedSheet>, InternalError> {
    let bytes = read_bounded_file(file, config.max_decoded_bytes.max(128 * 1024 * 1024))?;
    if bytes.len() < 512 || &bytes[0..8] != b"\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" {
        return Err(InternalError::corrupt(
            "invalid_ole_xls",
            "Файл .xls не является корректным OLE2-контейнером.",
        ));
    }

    // Xls reads every sheet into dense ranges while opening; calamine's default
    // budget (100M cells incl. empty ones) lets a tiny file allocate gigabytes
    // before any of our checks run. Keep the dense budget proportional to max_cells.
    let mut xls_options = XlsOptions::default();
    xls_options.max_cells = config
        .max_cells
        .max(1)
        .saturating_mul(8)
        .min(xls_options.max_cells);
    let mut book =
        Xls::new_with_options(Cursor::new(bytes.as_slice()), xls_options).map_err(|err| {
            if matches!(err, XlsError::CellLimitExceeded { .. }) {
                return InternalError::limit(
                    "max_cells",
                    format!("Превышен лимит ячеек .xls: {err}"),
                    false,
                );
            }
            InternalError::corrupt(
                "calamine_xls_open",
                format!("Не удалось открыть .xls: {err}"),
            )
        })?;

    let metadata_sheets: Vec<(String, String)> = book
        .sheets_metadata()
        .iter()
        .filter(|s| s.typ == SheetType::WorkSheet)
        .map(|s| {
            let state = match s.visible {
                SheetVisible::Visible => "visible",
                SheetVisible::Hidden => "hidden",
                SheetVisible::VeryHidden => "veryHidden",
            };
            (s.name.clone(), state.to_owned())
        })
        .collect();

    read_calamine_workbook(&mut book, &metadata_sheets, config, filter)
}

fn read_bounded_file(
    mut file: File,
    max_bytes: usize,
) -> std::result::Result<Vec<u8>, InternalError> {
    let len = file.metadata().map(|m| m.len() as usize).unwrap_or(0);
    if len > max_bytes {
        return Err(InternalError::limit(
            "max_file_bytes",
            "Размер файла превышает допустимый предел декодирования.",
            false,
        ));
    }
    let mut bytes = Vec::with_capacity(len);
    file.read_to_end(&mut bytes).map_err(|err| {
        InternalError::corrupt("read_failed", format!("Ошибка чтения файла: {err}"))
    })?;
    Ok(bytes)
}

trait MergeLookup {
    fn merges_for_sheet(&mut self, name: &str) -> Result<Vec<Dimensions>, String>;
}

impl<RS: Read + Seek> MergeLookup for Xls<RS> {
    fn merges_for_sheet(&mut self, name: &str) -> Result<Vec<Dimensions>, String> {
        self.merge_cells_by_sheet_name(name)
            .map_err(|e| e.to_string())
    }
}

impl<RS: Read + Seek> MergeLookup for Xlsb<RS> {
    fn merges_for_sheet(&mut self, name: &str) -> Result<Vec<Dimensions>, String> {
        self.merge_cells_by_sheet_name(name)
            .map_err(|e| e.to_string())
    }
}

fn read_calamine_workbook<R: Reader<Cursor<T>> + MergeLookup, T: AsRef<[u8]>>(
    book: &mut R,
    explicit_headers: &[(String, String)],
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<Vec<ParsedSheet>, InternalError>
where
    R::Error: std::fmt::Display,
{
    let headers: Vec<(String, String)> = if explicit_headers.is_empty() {
        book.sheets_metadata()
            .iter()
            .filter(|s| s.typ == SheetType::WorkSheet)
            .map(|s| {
                let state = match s.visible {
                    SheetVisible::Visible => "visible",
                    SheetVisible::Hidden => "hidden",
                    SheetVisible::VeryHidden => "veryHidden",
                };
                (s.name.clone(), state.to_owned())
            })
            .collect()
    } else {
        explicit_headers.to_vec()
    };

    let has_eligible = filter.headers_have_eligible_sheet(&headers);
    let mut total_rows: usize = 0;
    let mut total_cells: usize = 0;
    let mut parsed = Vec::with_capacity(headers.len());

    for (sheet_name, sheet_state) in headers {
        let range = book.worksheet_range(&sheet_name).map_err(|err| {
            InternalError::corrupt(
                "worksheet_read_failed",
                format!("Ошибка чтения листа '{sheet_name}': {err}"),
            )
        })?;
        let raw_merges = book.merges_for_sheet(&sheet_name).unwrap_or_default();
        let merges: Vec<MergeRange> = raw_merges
            .into_iter()
            .filter(|d| d.end.0 >= d.start.0 && d.end.1 >= d.start.1)
            // Raw u32 bounds from the file: `+ 1` on u32::MAX would overflow.
            .filter(|d| d.end.0 < MAX_XLSX_ROW && d.end.1 < MAX_XLSX_COL)
            .map(|d| MergeRange {
                start_row: d.start.0 + 1,
                start_col: d.start.1 + 1,
                end_row: d.end.0 + 1,
                end_col: d.end.1 + 1,
            })
            .collect();

        let mut formulas = BTreeMap::new();
        if let Ok(frange) = book.worksheet_formula(&sheet_name)
            && let Some((base_r, base_c)) = frange.start()
        {
            for (r, c, f) in frange.used_cells() {
                let row1 = base_r + (r as u32) + 1;
                let col1 = base_c + (c as u32) + 1;
                let trimmed = f.trim();
                if !trimmed.is_empty() {
                    let norm = if trimmed.starts_with('=') {
                        trimmed.to_owned()
                    } else {
                        format!("={trimmed}")
                    };
                    formulas.insert((row1, col1), norm);
                }
            }
        }

        let mut values = BTreeMap::new();
        let mut cell_types = BTreeMap::new();
        let mut sheet_max_row: usize = 0;
        let mut used_count: usize = 0;

        if let Some((base_r, base_c)) = range.start() {
            for (r, c, cell_data) in range.used_cells() {
                let row1 = base_r + (r as u32) + 1;
                let col1 = base_c + (c as u32) + 1;
                sheet_max_row = sheet_max_row.max(row1 as usize);
                used_count += 1;

                if let Some((val, ctype)) = stringify_calamine_data(cell_data)
                    && !val.is_empty()
                {
                    values.insert((row1, col1), val);
                    cell_types.insert((row1, col1), ctype);
                }
            }
        }

        total_rows = total_rows.saturating_add(sheet_max_row);
        if total_rows > config.max_rows {
            return Err(InternalError::limit(
                "max_rows",
                format!("Превышен лимит строк ({total_rows} > {}).", config.max_rows),
                !has_eligible,
            ));
        }

        let merge_area: usize = merges.iter().map(|m| m.area()).sum();
        total_cells = total_cells
            .saturating_add(used_count)
            .saturating_add(merge_area);
        if total_cells > config.max_cells {
            return Err(InternalError::limit(
                "max_cells",
                format!(
                    "Превышен бюджет ячеек ({total_cells} > {}).",
                    config.max_cells
                ),
                !has_eligible,
            ));
        }

        parsed.push(ParsedSheet {
            name: sheet_name,
            state: sheet_state,
            values,
            merges,
            formulas,
            cell_types,
        });
    }

    Ok(parsed)
}

fn stringify_calamine_data(data: &Data) -> Option<(String, &'static str)> {
    match data {
        Data::Empty => None,
        Data::String(s) => {
            let t = s.trim().to_owned();
            (!t.is_empty()).then_some((t, "s"))
        }
        Data::Int(i) => Some((i.to_string(), "n")),
        Data::Float(f) => {
            if f.is_finite() {
                Some((format_php_float(*f), "n"))
            } else {
                None
            }
        }
        Data::Bool(b) => Some((if *b { "1" } else { "0" }.to_owned(), "b")),
        Data::DateTime(dt) => {
            let v = dt.as_f64();
            if v.is_finite() {
                Some((format_php_float(v), "d"))
            } else {
                None
            }
        }
        Data::DateTimeIso(s) | Data::DurationIso(s) => {
            let t = s.trim().to_owned();
            (!t.is_empty()).then_some((t, "d"))
        }
        Data::Error(e) => Some((e.to_string(), "e")),
    }
}

fn build_prepare_outcome(
    parsed_sheets: Vec<ParsedSheet>,
    config: &ExcelPrepareConfig,
    filter: &CompiledSheetFilter,
) -> std::result::Result<PrepareOutcome, InternalError> {
    let mut prepared_cache: Vec<PreparedSheet> = Vec::with_capacity(parsed_sheets.len());

    for mut sheet in parsed_sheets {
        // Merge propagation clones the anchor into every covered cell; the area is
        // budgeted in cells, so also bound the bytes it can allocate.
        let mut merge_bytes: usize = 0;
        for merge in &sheet.merges {
            let anchor = sheet
                .values
                .get(&(merge.start_row, merge.start_col))
                .cloned()
                .unwrap_or_default();
            merge_bytes = merge_bytes.saturating_add(anchor.len().saturating_mul(merge.area()));
            if merge_bytes > MAX_SHEET_VALUE_BYTES {
                return Err(InternalError::limit(
                    "max_text_bytes",
                    format!(
                        "Превышен лимит объёма объединённых ячеек на листе {}.",
                        sheet.name
                    ),
                    false,
                ));
            }
            for r in merge.start_row..=merge.end_row {
                for c in merge.start_col..=merge.end_col {
                    if anchor.is_empty() {
                        sheet.values.remove(&(r, c));
                    } else {
                        sheet.values.insert((r, c), anchor.clone());
                    }
                }
            }
        }

        let mut rows: BTreeMap<u32, BTreeMap<u32, String>> = BTreeMap::new();
        let mut col_set: BTreeSet<u32> = BTreeSet::new();
        for ((r, c), v) in sheet.values {
            if v.is_empty() {
                continue;
            }
            col_set.insert(c);
            rows.entry(r).or_default().insert(c, v);
        }

        prepared_cache.push(PreparedSheet {
            name: sheet.name,
            state: sheet.state,
            rows,
            columns: col_set.into_iter().collect(),
            formulas: sheet.formulas,
            cell_types: sheet.cell_types,
        });
    }

    let mut kept_indices: Vec<usize> = Vec::new();
    let mut hidden_structured_sheets: Vec<String> = Vec::new();
    let mut hidden_structured_candidate_indices: Vec<usize> = Vec::new();
    let mut filtered_service_sheets: Vec<String> = Vec::new();

    for (idx, sheet) in prepared_cache.iter().enumerate() {
        let has_non_empty_rows = !sheet.rows.is_empty();
        let is_hidden = sheet.state != "visible";
        let is_smeta_ru = filter.is_smeta_ru_structured(&sheet.name);

        if is_hidden {
            if is_smeta_ru {
                hidden_structured_sheets.push(sheet.name.clone());
                if has_non_empty_rows {
                    hidden_structured_candidate_indices.push(idx);
                }
            } else {
                filtered_service_sheets.push(sheet.name.clone());
            }
            continue;
        }

        if filter.is_service_sheet(&sheet.name) {
            filtered_service_sheets.push(sheet.name.clone());
            if is_smeta_ru && has_non_empty_rows {
                hidden_structured_candidate_indices.push(idx);
            }
            continue;
        }

        if !has_non_empty_rows {
            filtered_service_sheets.push(sheet.name.clone());
            continue;
        }

        kept_indices.push(idx);
    }

    let mut preserved_smeta_ru_fallback = false;
    if kept_indices.is_empty() && !hidden_structured_candidate_indices.is_empty() {
        kept_indices = hidden_structured_candidate_indices;
        preserved_smeta_ru_fallback = true;
    }

    let has_smeta_ru_source_sheets = !hidden_structured_sheets.is_empty();
    let effective_max_text_bytes = config.max_text_bytes.max(1);
    let mut remaining_grid_positions = config.max_cells.max(1);

    let mut out_lines: Vec<String> = vec![TEXT_GRID_ESCAPED_MARKER.to_owned()];
    let mut emitted_bytes = out_lines[0].len();
    let mut total_rows: usize = 0;

    let mut visible_sheets_meta = Vec::with_capacity(kept_indices.len());
    let mut previews = Vec::new();
    let mut candidate_sheets = Vec::with_capacity(kept_indices.len());
    let mut total_candidate_rows = 0usize;
    let mut total_priced_rows = 0usize;
    let mut total_quantity_rows = 0usize;

    for (kept_pos, &idx) in kept_indices.iter().enumerate() {
        let sheet = &prepared_cache[idx];
        let row_count = sheet.rows.len();
        let col_count = sheet.columns.len();

        if let Some(max_rows) = remaining_grid_positions.checked_div(col_count) {
            if row_count > max_rows {
                return Err(InternalError::limit(
                    "grid_cells_budget",
                    "Превышен лимит размерности текстовой сетки.",
                    false,
                ));
            }
            remaining_grid_positions -= row_count * col_count;
        }

        // A line break in an ODS/XLSX sheet name would split the header and turn
        // its tail into a fake row for decodeTextGridSheets and position_manifest.
        let header_line = format!("## SHEET: {}", sheet.name.replace(['\r', '\n', '\t'], " "));
        emitted_bytes = emitted_bytes.saturating_add(1 + header_line.len());
        if emitted_bytes > effective_max_text_bytes {
            return Err(InternalError::limit(
                "max_text_bytes",
                "Размер текстовой сетки превышает max_text_bytes.",
                false,
            ));
        }
        out_lines.push(header_line);

        let mut sheet_row_lines = Vec::with_capacity(row_count);
        for (&excel_row, row_values) in &sheet.rows {
            if row_values.is_empty() {
                continue;
            }
            let anchor_line = format!("[sheet:{}:row:{excel_row}]", kept_pos + 1);
            let row_prefix = excel_row.to_string();
            let mut projected_bytes = emitted_bytes + 1 + anchor_line.len() + 1 + row_prefix.len();
            if projected_bytes > effective_max_text_bytes {
                return Err(InternalError::limit(
                    "max_text_bytes",
                    "Размер текстовой сетки превышает max_text_bytes.",
                    false,
                ));
            }

            let mut row_line = String::with_capacity(row_prefix.len() + col_count * 12);
            row_line.push_str(&row_prefix);
            for &col in &sheet.columns {
                let raw = row_values.get(&col).map(String::as_str).unwrap_or("");
                let escaped = escape_text_grid_cell(raw);
                projected_bytes += 1 + escaped.len();
                if projected_bytes > effective_max_text_bytes {
                    return Err(InternalError::limit(
                        "max_text_bytes",
                        "Размер текстовой сетки превышает max_text_bytes.",
                        false,
                    ));
                }
                row_line.push('\t');
                row_line.push_str(&escaped);
            }

            emitted_bytes = projected_bytes;
            out_lines.push(anchor_line);
            out_lines.push(row_line.clone());
            sheet_row_lines.push(row_line);
            total_rows += 1;
        }

        visible_sheets_meta.push(VisibleSheetMeta {
            name: sheet.name.clone(),
            rows: row_count,
            cols: col_count,
            sheet_state: sheet.state.clone(),
        });

        if kept_pos < MANIFEST_PREVIEW_SHEETS {
            let head_end = row_count.min(MANIFEST_HEAD_ROWS);
            let tail_rows = if row_count > MANIFEST_HEAD_ROWS {
                let tail_start =
                    MANIFEST_HEAD_ROWS.max(row_count.saturating_sub(MANIFEST_TAIL_ROWS));
                sheet_row_lines[tail_start..].to_vec()
            } else {
                Vec::new()
            };
            previews.push(SheetPreviewMeta {
                sheet: sheet.name.clone(),
                rows: row_count,
                cols: col_count,
                head_rows: sheet_row_lines[..head_end].to_vec(),
                tail_rows,
            });
        }

        let cand = classify_candidate_rows(sheet);
        total_candidate_rows += cand.candidate_rows;
        total_priced_rows += cand.priced_rows;
        total_quantity_rows += cand.quantity_rows;
        candidate_sheets.push(cand);
    }

    let candidate_row_candidates = CandidateRowCandidates {
        total_candidate_rows,
        total_priced_rows,
        total_quantity_rows,
        sheets: candidate_sheets,
    };

    let raw_cells = if config.include_raw_cells {
        Some(build_raw_cells_index(&prepared_cache, &kept_indices))
    } else {
        None
    };

    let workbook_manifest = WorkbookManifest {
        visible_sheets: visible_sheets_meta,
        hidden_structured_sheets: hidden_structured_sheets.clone(),
        filtered_service_sheets,
        has_smeta_ru_source_sheets,
        preserved_smeta_ru_fallback,
        previews,
        candidate_row_candidates: candidate_row_candidates.clone(),
    };

    let text = out_lines.join("\n");
    Ok(PrepareOutcome::Ok(Box::new(ExcelPrepareSuccess {
        ok: true,
        position_manifest: crate::position_manifest::grid(&text),
        text,
        sheets: kept_indices.len(),
        rows: total_rows,
        hidden_structured_sheets,
        workbook_manifest,
        candidate_row_candidates,
        raw_cells,
    })))
}

// Это метрика плотности листа. Ресурсы и затраты одной позиции РИМ
// могут дать десятки кандидатов, поэтому их нельзя переносить в rows_expected.
fn classify_candidate_rows(sheet: &PreparedSheet) -> CandidateSheetSummary {
    let mut candidate_rows = 0usize;
    let mut priced_rows = 0usize;
    let mut quantity_rows = 0usize;
    let mut header_rows = 0usize;
    let mut total_rows = 0usize;
    let mut excel_rows = Vec::new();
    let mut truncated = false;

    for (&excel_row, row_values) in &sheet.rows {
        let non_empty: Vec<&str> = row_values
            .values()
            .map(|s| s.trim())
            .filter(|s| !s.is_empty())
            .collect();
        if non_empty.is_empty() {
            continue;
        }

        if is_column_numbering_row(&non_empty) {
            header_rows += 1;
            continue;
        }

        let joined_lower = non_empty.join(" ").to_lowercase();
        if is_total_or_summary_text(&joined_lower) {
            total_rows += 1;
            continue;
        }
        if is_metadata_or_signature_text(&joined_lower) {
            continue;
        }

        let mut numeric_count = 0usize;
        let mut decimal_or_large_numeric_count = 0usize;
        let mut has_descriptive_text = false;
        let mut has_unit_hint = false;

        for val in &non_empty {
            if let Some(num) = parse_loose_number(val) {
                numeric_count += 1;
                if num.fract().abs() > 1e-9 || num >= 20.0 {
                    decimal_or_large_numeric_count += 1;
                }
            } else {
                let char_len = val.chars().count();
                let has_alpha = val.chars().any(char::is_alphabetic);
                if has_alpha && is_unit_token(val) {
                    has_unit_hint = true;
                } else if has_alpha && char_len >= 5 && !is_code_token(val) {
                    has_descriptive_text = true;
                }
            }
        }

        if is_table_header_text(&joined_lower, decimal_or_large_numeric_count) {
            header_rows += 1;
            continue;
        }

        if has_descriptive_text && (numeric_count >= 2 || (numeric_count == 1 && has_unit_hint)) {
            candidate_rows += 1;
            if numeric_count >= 2 {
                priced_rows += 1;
            } else {
                quantity_rows += 1;
            }
            if excel_rows.len() < MAX_CANDIDATE_ROW_LIST {
                excel_rows.push(excel_row);
            } else {
                truncated = true;
            }
        }
    }

    CandidateSheetSummary {
        sheet: sheet.name.clone(),
        non_empty_rows: sheet.rows.len(),
        candidate_rows,
        candidate_physical_rows: candidate_rows,
        priced_rows,
        quantity_rows,
        header_rows,
        total_rows,
        excel_rows,
        truncated,
    }
}

fn is_column_numbering_row(cells: &[&str]) -> bool {
    if cells.len() < 3 {
        return false;
    }
    let mut seq = 0usize;
    let mut prev: Option<i64> = None;
    for cell in cells {
        let Ok(n) = cell.parse::<i64>() else {
            return false;
        };
        if !(1..=30).contains(&n) {
            return false;
        }
        if let Some(p) = prev
            && n != p + 1
        {
            return false;
        }
        prev = Some(n);
        seq += 1;
    }
    seq >= 3
}

fn is_total_or_summary_text(lower: &str) -> bool {
    let trimmed = lower.trim_start();
    trimmed.starts_with("итого ")
        || trimmed == "итого"
        || trimmed.starts_with("итого:")
        || trimmed.starts_with("всего ")
        || trimmed == "всего"
        || trimmed.starts_with("всего:")
        || trimmed.contains("итого по разделу")
        || trimmed.contains("итого по подразделу")
        || trimmed.contains("итого по смете")
        || trimmed.contains("всего по смете")
        || trimmed.contains("всего с учетом ндс")
        || trimmed.contains("всего с ндс")
        || trimmed.starts_with("в том числе")
        || trimmed.starts_with("в т.ч.")
        || trimmed.starts_with("ндс ")
        || trimmed.starts_with("налог на добавленную стоимость")
}

fn is_metadata_or_signature_text(lower: &str) -> bool {
    let trimmed = lower.trim_start();
    trimmed.starts_with("составил")
        || trimmed.starts_with("проверил")
        || trimmed.starts_with("утверждаю")
        || trimmed.starts_with("согласовано")
        || trimmed.starts_with("заказчик:")
        || trimmed.starts_with("подрядчик:")
        || trimmed.starts_with("наименование стройки")
        || trimmed.starts_with("наименование объекта")
        || trimmed.starts_with("локальный сметный расчет")
        || trimmed.starts_with("локальная смета")
        || trimmed.starts_with("основание:")
        || trimmed.starts_with("дата составления")
}

fn is_table_header_text(lower: &str, decimal_or_large_numeric_count: usize) -> bool {
    if decimal_or_large_numeric_count > 0 {
        return false;
    }
    let cues = [
        "наименование",
        "ед. изм",
        "единица измерения",
        "количество",
        "кол-во",
        "цена",
        "стоимость",
        "всего",
        "шифр",
        "обоснование",
        "№ п/п",
    ];
    let hits = cues.iter().filter(|cue| lower.contains(*cue)).count();
    hits >= 2
}

fn parse_loose_number(raw: &str) -> Option<f64> {
    let cleaned = raw
        .trim()
        .replace([' ', '\u{00A0}', '\u{202F}'], "")
        .replace(',', ".");
    if cleaned.is_empty() || cleaned == "-" || cleaned == "+" {
        return None;
    }
    let v = cleaned.parse::<f64>().ok()?;
    v.is_finite().then_some(v)
}

fn is_unit_token(val: &str) -> bool {
    let lower = val.trim().to_lowercase();
    lower.chars().count() <= 16
        && matches!(
            lower.as_str(),
            "шт" | "шт."
                | "м"
                | "м2"
                | "м²"
                | "м3"
                | "м³"
                | "т"
                | "кг"
                | "г"
                | "л"
                | "компл"
                | "компл."
                | "усл. ед"
                | "маш.-ч"
                | "чел.-ч"
                | "чел.-час"
                | "100 м2"
                | "100 м3"
                | "1000 шт"
                | "100 шт"
                | "1 т"
                | "пог. м"
                | "п.м."
                | "ед"
                | "руб"
                | "%"
        )
}

fn is_code_token(val: &str) -> bool {
    let t = val.trim();
    t.chars().count() <= 28
        && !t.contains(' ')
        && t.bytes().any(|b| b.is_ascii_digit())
        && t.bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'-' | b'.' | b'_' | b'/'))
}

fn build_raw_cells_index(prepared: &[PreparedSheet], kept_indices: &[usize]) -> RawCellsIndex {
    let mut total_non_empty_cells = 0usize;
    let mut total_formula_cells = 0usize;
    let mut used_bytes = 256usize;
    let mut truncated = false;
    let mut sheets = Vec::with_capacity(kept_indices.len());

    for (kept_pos, &idx) in kept_indices.iter().enumerate() {
        let sheet = &prepared[idx];
        let mut sheet_non_empty = 0usize;
        let mut sheet_formulas = 0usize;
        let mut cells = Vec::new();

        for (&row, row_values) in &sheet.rows {
            for (&col, val) in row_values {
                sheet_non_empty += 1;
                let formula = sheet.formulas.get(&(row, col)).cloned();
                if formula.is_some() {
                    sheet_formulas += 1;
                }
                if !truncated {
                    let letter = column_letter(col);
                    let cell_addr = format!("{letter}{row}");
                    let ctype = sheet.cell_types.get(&(row, col)).copied().unwrap_or("s");
                    let est_len =
                        64 + cell_addr.len() + val.len() + formula.as_deref().map_or(0, str::len);
                    if used_bytes + est_len > MAX_RAW_CELLS_JSON_BYTES {
                        truncated = true;
                    } else {
                        used_bytes += est_len;
                        cells.push(RawCellEntry {
                            row,
                            col,
                            cell: cell_addr,
                            raw: val.clone(),
                            formula,
                            cell_type: ctype.to_owned(),
                        });
                    }
                }
            }
        }

        total_non_empty_cells += sheet_non_empty;
        total_formula_cells += sheet_formulas;
        let columns = sheet
            .columns
            .iter()
            .map(|&col| RawColumnMeta {
                col,
                letter: column_letter(col),
            })
            .collect();

        sheets.push(RawSheetIndex {
            sheet: sheet.name.clone(),
            sheet_number: kept_pos + 1,
            non_empty_cells: sheet_non_empty,
            formula_cells: sheet_formulas,
            columns,
            cells,
        });
    }

    RawCellsIndex {
        truncated,
        total_non_empty_cells,
        total_formula_cells,
        sheets,
    }
}

fn column_letter(mut col: u32) -> String {
    let mut chars = Vec::new();
    while col > 0 {
        let rem = ((col - 1) % 26) as u8;
        chars.push((b'A' + rem) as char);
        col = (col - 1) / 26;
    }
    chars.into_iter().rev().collect()
}

pub fn escape_text_grid_cell(cell: &str) -> String {
    let mut out = String::with_capacity(cell.len());
    let mut chars = cell.chars().peekable();
    while let Some(ch) = chars.next() {
        match ch {
            '\\' => out.push_str("\\\\"),
            '\r' => {
                if chars.peek() == Some(&'\n') {
                    chars.next();
                }
                out.push_str("\\n");
            }
            '\n' => out.push_str("\\n"),
            '\t' => out.push_str("\\t"),
            other => out.push(other),
        }
    }
    out
}

/// Formats a binary cell value (calamine xls/xlsb, ODS formula caches) without float noise.
///
/// A fixed `{:.10}` leaked binary noise into large money values
/// (12345678901.23 -> "12345678901.2299995422"). Excel keeps 15 significant digits,
/// so use the same fixed precision as EstimateBcMath::floatText without a second rounding.
/// The 10-decimal cap is kept for tiny residues such as `=A1-B1` -> 1.42e-14 -> "0".
pub fn format_php_float(value: f64) -> String {
    if !value.is_finite() {
        return String::new();
    }
    if value == 0.0 {
        return "0".to_owned();
    }
    if value.abs() >= 1e15 {
        let scientific = format!("{value:.14e}");
        let (mantissa, exponent) = scientific.split_once('e').unwrap();
        return mantissa.replace('.', "") + &"0".repeat(exponent.parse::<usize>().unwrap() - 14);
    }
    let decimals = (14.0 - value.abs().log10().floor()).clamp(0.0, 10.0) as usize;
    let mut s = format!("{value:.decimals$}");
    if s.contains('.') {
        while s.ends_with('0') {
            s.pop();
        }
        if s.ends_with('.') {
            s.pop();
        }
    }
    if s == "-0" { "0".to_owned() } else { s }
}

fn is_raw_numeric_literal(value: &str) -> bool {
    let s = value.trim();
    if s.is_empty() {
        return false;
    }
    let bytes = s.as_bytes();
    let mut idx = 0usize;
    if matches!(bytes[idx], b'+' | b'-') {
        idx += 1;
        if idx >= bytes.len() {
            return false;
        }
    }
    let mut digits_before_dot = 0usize;
    while idx < bytes.len() && bytes[idx].is_ascii_digit() {
        digits_before_dot += 1;
        idx += 1;
    }
    let mut digits_after_dot = 0usize;
    if idx < bytes.len() && bytes[idx] == b'.' {
        idx += 1;
        while idx < bytes.len() && bytes[idx].is_ascii_digit() {
            digits_after_dot += 1;
            idx += 1;
        }
    }
    if digits_before_dot == 0 && digits_after_dot == 0 {
        return false;
    }
    if idx < bytes.len() && matches!(bytes[idx], b'e' | b'E') {
        idx += 1;
        if idx < bytes.len() && matches!(bytes[idx], b'+' | b'-') {
            idx += 1;
        }
        let mut exp_digits = 0usize;
        while idx < bytes.len() && bytes[idx].is_ascii_digit() {
            exp_digits += 1;
            idx += 1;
        }
        if exp_digits == 0 {
            return false;
        }
    }
    idx == bytes.len()
}

/// Mirrors App\Support\Numbers\DecimalNormalizer::normalize() without binary float coercion.
pub fn normalize_decimal(raw: &str, allow_leading_dot: bool, max_exponent: i32) -> Option<String> {
    let trimmed = raw.trim();
    if trimmed.is_empty() || trimmed == "-" || trimmed == "+" {
        return None;
    }

    let without_spaces: String = trimmed
        .chars()
        .filter(|&c| !matches!(c, ' ' | '\u{00A0}' | '\u{202F}'))
        .map(|c| if c == ',' { '.' } else { c })
        .collect();

    let mut dotted = without_spaces
        .strip_prefix('+')
        .unwrap_or(&without_spaces)
        .to_owned();

    if allow_leading_dot {
        if dotted.starts_with('.') {
            dotted = format!("0{dotted}");
        } else if let Some(rest) = dotted.strip_prefix("-.") {
            dotted = format!("-0.{rest}");
        }

        if let Some(dot_pos) = dotted.find('.') {
            let after_dot = &dotted[dot_pos + 1..];
            if after_dot.is_empty() || after_dot.starts_with(['e', 'E']) {
                let mut rebuilt = dotted[..dot_pos].to_owned();
                rebuilt.push_str(after_dot);
                dotted = rebuilt;
            }
        }
    }

    if let Some(e_pos) = dotted.find(['e', 'E']) {
        let mantissa = &dotted[..e_pos];
        let exp_str = &dotted[e_pos + 1..];
        if mantissa.is_empty() || exp_str.is_empty() {
            return None;
        }
        let exp_trim = exp_str.trim_start_matches(['+', '-', '0']);
        if exp_trim.len() > 6 {
            return None;
        }
        let exponent: i32 = exp_str.parse().ok()?;
        if exponent.abs() > max_exponent {
            return None;
        }

        let (sign, unsigned) = if let Some(r) = mantissa.strip_prefix('-') {
            ("-", r)
        } else {
            ("", mantissa)
        };
        let (int_part, frac_part) = unsigned.split_once('.').unwrap_or((unsigned, ""));
        if int_part.is_empty()
            || !int_part.bytes().all(|b| b.is_ascii_digit())
            || !frac_part.bytes().all(|b| b.is_ascii_digit())
        {
            return None;
        }

        let mut digits = format!("{int_part}{frac_part}");
        let point_pos = (int_part.len() as i32) + exponent;
        let final_point: usize;
        if point_pos <= 0 {
            let zeros = "0".repeat((-point_pos + 1) as usize);
            digits = format!("{zeros}{digits}");
            final_point = 1;
        } else if (point_pos as usize) > digits.len() {
            let zeros = "0".repeat((point_pos as usize) - digits.len());
            digits.push_str(&zeros);
            final_point = point_pos as usize;
        } else {
            final_point = point_pos as usize;
        }

        let int_res = &digits[..final_point];
        let frac_res = &digits[final_point..];
        dotted = if frac_res.is_empty() {
            format!("{sign}{int_res}")
        } else {
            format!("{sign}{int_res}.{frac_res}")
        };
    }

    if is_well_formed_bcmath(&dotted) {
        Some(dotted)
    } else {
        None
    }
}

fn is_well_formed_bcmath(value: &str) -> bool {
    let unsigned = value.strip_prefix('-').unwrap_or(value);
    if unsigned.is_empty() {
        return false;
    }
    match unsigned.split_once('.') {
        Some((int_part, frac_part)) => {
            !int_part.is_empty()
                && !frac_part.is_empty()
                && int_part.bytes().all(|b| b.is_ascii_digit())
                && frac_part.bytes().all(|b| b.is_ascii_digit())
        }
        None => unsigned.bytes().all(|b| b.is_ascii_digit()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn php_float_drops_binary_noise() {
        assert_eq!(format_php_float(0.1 + 0.2), "0.3");
        assert_eq!(format_php_float(12_345_678_901.23), "12345678901.23");
        assert_eq!(format_php_float(1_234_567.89), "1234567.89");
        assert_eq!(format_php_float(-1.421_085_471_520_2e-14), "0");
        assert_eq!(format_php_float(-0.0), "0");
        assert_eq!(format_php_float(0.000_123_456_789_012), "0.0001234568");
        assert_eq!(format_php_float(45_000.5), "45000.5");
        assert_eq!(
            format_php_float(1_234_567_890_123_456.0),
            "1234567890123460"
        );
    }

    #[test]
    fn ooxml_escapes_match_phpspreadsheet() {
        assert_eq!(decode_ooxml_escapes("Кабель_x000D_\nВВГ"), "Кабель\r\nВВГ");
        assert_eq!(decode_ooxml_escapes("_x005F_x000D_"), "_x000D_");
        assert_eq!(decode_ooxml_escapes("_xD83D__xDE00_"), "\u{1F600}");
        assert_eq!(decode_ooxml_escapes("_xD800_"), "\u{FFFD}");
        assert_eq!(decode_ooxml_escapes("_x000d_ без"), "_x000d_ без");
    }
    use std::io::Write;
    use std::path::PathBuf;
    use zip::ZipWriter;
    use zip::write::SimpleFileOptions;

    struct TempDirGuard(PathBuf);

    impl TempDirGuard {
        fn new(tag: &str) -> Self {
            let dir = std::env::temp_dir().join(format!(
                "agelto-excel-prep-{tag}-{}-{}",
                std::process::id(),
                std::time::SystemTime::now()
                    .duration_since(std::time::UNIX_EPOCH)
                    .map(|d| d.as_nanos())
                    .unwrap_or(0)
            ));
            std::fs::create_dir_all(&dir).unwrap();
            Self(dir)
        }
    }

    impl Drop for TempDirGuard {
        fn drop(&mut self) {
            let _ = std::fs::remove_dir_all(&self.0);
        }
    }

    fn write_zip(path: &Path, entries: &[(&str, &[u8])]) {
        let f = File::create(path).unwrap();
        let mut zw = ZipWriter::new(f);
        let opts = SimpleFileOptions::default();
        for (name, bytes) in entries {
            zw.start_file(*name, opts).unwrap();
            zw.write_all(bytes).unwrap();
        }
        zw.finish().unwrap();
    }

    fn default_config() -> ExcelPrepareConfig {
        ExcelPrepareConfig {
            extension: None,
            filter_rules: SheetFilterRules::default(),
            max_rows: 20_000,
            max_cells: 2_000_000,
            max_zip_entries: 10_000,
            max_decoded_bytes: 128 * 1024 * 1024,
            max_compression_ratio: 100,
            max_text_bytes: 16 * 1024 * 1024,
            check_xml_entities: true,
            include_raw_cells: true,
        }
    }

    fn minimal_xlsx_bytes(sheet_xml: &str) -> Vec<(&'static str, Vec<u8>)> {
        vec![
            (
                "_rels/.rels",
                r#"<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>"#.as_bytes().to_vec(),
            ),
            (
                "xl/workbook.xml",
                r#"<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Смета" sheetId="1" r:id="rId1"/></sheets></workbook>"#.as_bytes().to_vec(),
            ),
            (
                "xl/_rels/workbook.xml.rels",
                r#"<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>"#.as_bytes().to_vec(),
            ),
            ("xl/worksheets/sheet1.xml", sheet_xml.as_bytes().to_vec()),
        ]
    }

    #[test]
    fn rim_physical_rows_are_not_logical_positions() {
        let fixtures = Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("../../tests/Fixtures/Procurement/Extraction");
        for (case, physical, positions) in [(600, 348, 34), (602, 663, 118)] {
            let path = fixtures.join(format!("rim-{case}.xlsx"));
            let PrepareOutcome::Ok(ok) = prepare_workbook(&path, &default_config()) else {
                panic!("could not prepare #{case}");
            };
            let sheet = &ok.candidate_row_candidates.sheets[0];
            assert_eq!(sheet.candidate_rows, physical);
            assert_eq!(sheet.candidate_physical_rows, physical);
            assert_eq!(ok.position_manifest["confidence"], "exact");
            assert_eq!(ok.position_manifest["total_positions"], positions);
        }
    }

    #[test]
    fn escaped_v1_preserves_exact_decimals_merges_and_candidate_counts() {
        let dir = TempDirGuard::new("xlsx-exact");
        let path = dir.0.join("exact.xlsx");
        let sheet_xml = r#"<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1"><c r="A1" t="inlineStr"><is><t>Раздел 1</t></is></c><c r="B1" t="inlineStr"><is><t>Скрыто</t></is></c></row>
    <row r="2"><c r="B2" t="inlineStr"><is><t>Неякорное</t></is></c></row>
    <row r="4"><c r="A4" t="inlineStr"><is><t>Устройство перегородок</t></is></c><c r="B4" t="inlineStr"><is><t>шт</t></is></c><c r="C4"><v>10</v></c><c r="D4"><v>99999999999999.99</v></c><c r="E4"><f>C4*2</f><v>20</v></c></row>
  </sheetData>
  <mergeCells count="2"><mergeCell ref="A1:B1"/><mergeCell ref="A2:B2"/></mergeCells>
</worksheet>"#;
        let parts = minimal_xlsx_bytes(sheet_xml);
        let refs: Vec<(&str, &[u8])> = parts.iter().map(|(k, v)| (*k, v.as_slice())).collect();
        write_zip(&path, &refs);

        let PrepareOutcome::Ok(ok) = prepare_workbook(&path, &default_config()) else {
            panic!("expected Ok outcome");
        };

        assert_eq!(ok.sheets, 1);
        assert_eq!(ok.rows, 2);
        assert!(ok.text.starts_with("## TEXT_GRID_FORMAT: escaped_v1\n"));
        assert!(ok.text.contains("1\tРаздел 1\tРаздел 1\t\t\t"));
        assert!(!ok.text.contains("Неякорное"));
        assert!(
            ok.text
                .contains("4\tУстройство перегородок\tшт\t10\t99999999999999.99\t20")
        );
        assert_eq!(ok.candidate_row_candidates.total_candidate_rows, 1);
        assert_eq!(ok.candidate_row_candidates.sheets[0].excel_rows, vec![4]);
        let raw_cells = ok.raw_cells.unwrap();
        assert_eq!(raw_cells.total_formula_cells, 1);
        assert!(
            raw_cells.sheets[0]
                .cells
                .iter()
                .any(|c| c.cell == "E4" && c.formula.as_deref() == Some("=C4*2"))
        );
    }

    #[test]
    fn rejects_xxe_doctype_prohibited_encoding_and_zip_traversal() {
        let dir = TempDirGuard::new("security");

        let xxe = dir.0.join("xxe.xlsx");
        let parts = minimal_xlsx_bytes(
            r#"<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE worksheet><worksheet><sheetData/></worksheet>"#,
        );
        let refs: Vec<(&str, &[u8])> = parts.iter().map(|(k, v)| (*k, v.as_slice())).collect();
        write_zip(&xxe, &refs);
        assert!(matches!(
            prepare_workbook(&xxe, &default_config()),
            PrepareOutcome::Rejected(f) if f.kind == ErrorKind::Security
        ));

        let utf7 = dir.0.join("utf7.xlsx");
        let parts = minimal_xlsx_bytes(r#"<?xml version="1.0" encoding="UTF-7"?><worksheet/>"#);
        let refs: Vec<(&str, &[u8])> = parts.iter().map(|(k, v)| (*k, v.as_slice())).collect();
        write_zip(&utf7, &refs);
        assert!(matches!(
            prepare_workbook(&utf7, &default_config()),
            PrepareOutcome::Rejected(f) if f.kind == ErrorKind::Security
        ));

        let trav = dir.0.join("trav.xlsx");
        write_zip(
            &trav,
            &[
                (
                    "xl/workbook.xml",
                    br#"<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Evil" sheetId="1" r:id="rId1"/></sheets></workbook>"#,
                ),
                (
                    "xl/_rels/workbook.xml.rels",
                    br#"<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="../../etc/passwd"/></Relationships>"#,
                ),
            ],
        );
        assert!(matches!(
            prepare_workbook(&trav, &default_config()),
            PrepareOutcome::Rejected(f) if f.kind == ErrorKind::Security
        ));
    }

    #[test]
    fn preserves_hidden_smeta_ru_fallback_and_ods_spans() {
        let dir = TempDirGuard::new("ods");
        let path = dir.0.join("smeta.ods");

        let styles_xml = br#"<?xml version="1.0" encoding="UTF-8"?>
<office:document-styles xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0">
  <office:styles>
    <style:style style:name="HiddenTbl" style:family="table"><style:table-properties table:display="false"/></style:style>
  </office:styles>
</office:document-styles>"#;
        let content_xml = r#"<?xml version="1.0" encoding="UTF-8"?>
<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">
  <office:body><office:spreadsheet>
    <table:table table:name="RV_DATA">
      <table:table-row><table:table-cell office:value-type="string"><text:p>meta</text:p></table:table-cell></table:table-row>
    </table:table>
    <table:table table:name="Source" table:style-name="HiddenTbl">
      <table:table-row>
        <table:table-cell office:value-type="string" table:number-columns-spanned="2"><text:p>Позиция ODS</text:p></table:table-cell>
        <table:covered-table-cell/>
        <table:table-cell office:value-type="float" office:value="12345678901234.56"/>
      </table:table-row>
      <table:table-row table:number-rows-repeated="1048575">
        <table:table-cell table:number-columns-repeated="1024"/>
      </table:table-row>
    </table:table>
  </office:spreadsheet></office:body>
</office:document-content>"#.as_bytes();

        write_zip(
            &path,
            &[
                (
                    "mimetype",
                    b"application/vnd.oasis.opendocument.spreadsheet",
                ),
                ("styles.xml", styles_xml),
                ("content.xml", content_xml),
            ],
        );

        let PrepareOutcome::Ok(ok) = prepare_workbook(&path, &default_config()) else {
            panic!("expected Ok outcome for ODS");
        };
        assert_eq!(ok.sheets, 1);
        assert_eq!(ok.hidden_structured_sheets, vec!["Source"]);
        assert!(ok.workbook_manifest.preserved_smeta_ru_fallback);
        assert_eq!(
            ok.workbook_manifest.filtered_service_sheets,
            vec!["RV_DATA"]
        );
        assert!(ok.text.contains("## SHEET: Source"));
        assert!(
            ok.text
                .contains("1\tПозиция ODS\tПозиция ODS\t12345678901234.56")
        );
    }

    #[test]
    fn reads_synthetic_xlsb_workbook_into_text_grid() {
        let dir = TempDirGuard::new("xlsb");
        let path = dir.0.join("sample.xlsb");

        fn biff_rec(id: u32, payload: &[u8]) -> Vec<u8> {
            let mut out = Vec::new();
            if id < 0x80 {
                out.push(id as u8);
            } else {
                out.push(((id & 0x7F) | 0x80) as u8);
                out.push(((id >> 7) & 0x7F) as u8);
            }
            let mut sz = payload.len();
            loop {
                let mut b = (sz & 0x7F) as u8;
                sz >>= 7;
                if sz > 0 {
                    b |= 0x80;
                }
                out.push(b);
                if sz == 0 {
                    break;
                }
            }
            out.extend_from_slice(payload);
            out
        }

        fn utf16_len_prefixed(s: &str) -> Vec<u8> {
            let units: Vec<u16> = s.encode_utf16().collect();
            let mut out = Vec::new();
            out.extend_from_slice(&(units.len() as u32).to_le_bytes());
            for u in units {
                out.extend_from_slice(&u.to_le_bytes());
            }
            out
        }

        let mut wb = Vec::new();
        wb.extend(biff_rec(0x0083, &[]));
        wb.extend(biff_rec(0x008F, &[]));
        let mut sh = Vec::new();
        sh.extend_from_slice(&0u32.to_le_bytes());
        sh.extend_from_slice(&1u32.to_le_bytes());
        sh.extend(utf16_len_prefixed("rId1"));
        sh.extend(utf16_len_prefixed("Смета"));
        wb.extend(biff_rec(0x009C, &sh));
        wb.extend(biff_rec(0x0090, &[]));
        wb.extend(biff_rec(0x0084, &[]));

        let mut ws = Vec::new();
        ws.extend(biff_rec(0x0081, &[]));
        let mut dim = Vec::new();
        dim.extend_from_slice(&0u32.to_le_bytes()); // rwFirst
        dim.extend_from_slice(&0u32.to_le_bytes()); // rwLast
        dim.extend_from_slice(&0u32.to_le_bytes()); // colFirst
        dim.extend_from_slice(&1u32.to_le_bytes()); // colLast
        ws.extend(biff_rec(0x0094, &dim)); // BrtWsDim
        ws.extend(biff_rec(0x0091, &[]));
        let mut row0 = Vec::new();
        row0.extend_from_slice(&0u32.to_le_bytes());
        row0.extend_from_slice(&[0u8; 13]);
        ws.extend(biff_rec(0x0000, &row0));
        let mut cell_st = Vec::new();
        cell_st.extend_from_slice(&0u32.to_le_bytes());
        cell_st.extend_from_slice(&0u32.to_le_bytes());
        cell_st.extend(utf16_len_prefixed("Монтаж кабеля"));
        ws.extend(biff_rec(0x0006, &cell_st));
        let mut cell_real = Vec::new();
        cell_real.extend_from_slice(&1u32.to_le_bytes());
        cell_real.extend_from_slice(&0u32.to_le_bytes());
        cell_real.extend_from_slice(&15.5f64.to_le_bytes());
        ws.extend(biff_rec(0x0005, &cell_real));
        ws.extend(biff_rec(0x0092, &[]));
        ws.extend(biff_rec(0x0082, &[]));

        write_zip(
            &path,
            &[
                (
                    "_rels/.rels",
                    br#"<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.bin"/></Relationships>"#,
                ),
                (
                    "xl/_rels/workbook.bin.rels",
                    br#"<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.bin"/></Relationships>"#,
                ),
                ("xl/workbook.bin", &wb),
                ("xl/worksheets/sheet1.bin", &ws),
            ],
        );

        let PrepareOutcome::Ok(ok) = prepare_workbook(&path, &default_config()) else {
            panic!("expected Ok outcome for synthetic XLSB");
        };
        assert_eq!(ok.sheets, 1);
        assert_eq!(ok.rows, 1);
        assert!(ok.text.contains("## SHEET: Смета"));
        assert!(ok.text.contains("1\tМонтаж кабеля\t15.5"));
    }
}
