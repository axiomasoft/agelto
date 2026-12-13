use std::collections::HashSet;
use std::fs;
use std::io::Read;
use std::path::Path;

use anyhow::{Context, Result};
use rust_decimal::Decimal;
use serde::Serialize;
use serde_json::Value;

#[derive(Debug, Serialize)]
pub struct ValidationReport {
    pub ok: bool,
    pub detected_format: String,
    pub estimate_count: usize,
    pub total_rows: usize,
    pub errors: Vec<ValidationIssue>,
    pub warnings: Vec<ValidationIssue>,
}

#[derive(Debug, Serialize)]
pub struct ValidationIssue {
    pub code: String,
    pub path: String,
    pub message: String,
    #[serde(skip)]
    pub source_ref: Option<String>,
    #[serde(skip)]
    pub expected: Option<String>,
    #[serde(skip)]
    pub actual: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct ValidationDiagnostic {
    pub rule: String,
    pub json_pointer: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub source_ref: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub expected: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub actual: Option<String>,
    pub message: String,
}

const MAX_INPUT_BYTES: u64 = 64 * 1024 * 1024;

pub fn validate_file(path: &Path) -> Result<ValidationReport> {
    let file =
        fs::File::open(path).with_context(|| format!("failed to read JSON {}", path.display()))?;
    let raw = read_bounded_utf8(file, MAX_INPUT_BYTES)
        .with_context(|| format!("failed to read JSON {}", path.display()))?;
    validate_str(&raw).with_context(|| format!("invalid JSON in {}", path.display()))
}

pub fn validate_stdin() -> Result<ValidationReport> {
    let raw = read_bounded_utf8(std::io::stdin(), MAX_INPUT_BYTES)
        .context("failed to read JSON from stdin")?;
    validate_str(&raw).context("invalid JSON on stdin")
}

fn read_bounded_utf8<R: Read>(reader: R, max_bytes: u64) -> Result<String> {
    let mut buf = Vec::new();
    reader
        .take(max_bytes.saturating_add(1))
        .read_to_end(&mut buf)?;
    if buf.len() as u64 > max_bytes {
        anyhow::bail!("JSON input exceeds maximum size of {max_bytes} bytes");
    }
    String::from_utf8(buf).context("input is not valid UTF-8")
}

pub fn validate_str(raw: &str) -> Result<ValidationReport> {
    let val: Value = serde_json::from_str(raw)?;
    Ok(validate_value(&val))
}

pub fn to_diagnostics(
    report: &ValidationReport,
    include_warnings: bool,
) -> Vec<ValidationDiagnostic> {
    let mut out: Vec<ValidationDiagnostic> =
        report.errors.iter().map(issue_to_diagnostic).collect();
    if include_warnings {
        out.extend(report.warnings.iter().map(issue_to_diagnostic));
    }
    out
}

fn issue_to_diagnostic(issue: &ValidationIssue) -> ValidationDiagnostic {
    ValidationDiagnostic {
        rule: issue.code.clone(),
        json_pointer: issue.path.clone(),
        source_ref: issue.source_ref.clone(),
        expected: issue.expected.clone(),
        actual: issue.actual.clone(),
        message: issue.message.clone(),
    }
}

pub fn validate_value(root: &Value) -> ValidationReport {
    let mut errors = Vec::new();
    let mut warnings = Vec::new();

    // Support canonical v2/v3 (`estimates[]`), compact wire (`e[]`), and `payload.{estimates,e}[]`.
    let (detected_format, est_prefix, is_compact, estimates_opt) =
        if let Some(arr) = root.get("estimates").and_then(Value::as_array) {
            (
                "canonical_v2_v3".to_string(),
                "/estimates",
                false,
                Some(arr.as_slice()),
            )
        } else if let Some(arr) = root.get("e").and_then(Value::as_array) {
            ("compact_v3".to_string(), "/e", true, Some(arr.as_slice()))
        } else if let Some(payload) = root
            .get("payload")
            .and_then(|p| p.get("estimates"))
            .and_then(Value::as_array)
        {
            (
                "envelope_v3".to_string(),
                "/payload/estimates",
                false,
                Some(payload.as_slice()),
            )
        } else if let Some(payload) = root
            .get("payload")
            .and_then(|p| p.get("e"))
            .and_then(Value::as_array)
        {
            (
                "envelope_compact_v3".to_string(),
                "/payload/e",
                true,
                Some(payload.as_slice()),
            )
        } else {
            ("unknown".to_string(), "/estimates", false, None)
        };

    let Some(estimates) = estimates_opt else {
        errors.push(ValidationIssue {
            code: "missing_estimates_array".into(),
            path: "/".into(),
            message: "Expected top-level 'estimates' (canonical), 'e' (compact), or 'payload.{estimates,e}' array".into(),
            source_ref: None,
            expected: None,
            actual: None,
        });
        return ValidationReport {
            ok: false,
            detected_format,
            estimate_count: 0,
            total_rows: 0,
            errors,
            warnings,
        };
    };

    let abs_tolerance = Decimal::new(5, 2); // 0.05
    let rel_tolerance = Decimal::new(5, 3); // 0.005
    let mut total_rows = 0usize;

    for (est_idx, est) in estimates.iter().enumerate() {
        let est_path = format!("{est_prefix}/{est_idx}");
        let default_sheet = est.get("sh").and_then(Value::as_str);
        let default_page = est.get("pg").and_then(Value::as_i64);
        let rows_key = if is_compact { "r" } else { "rows" };
        let Some(rows) = est.get(rows_key).and_then(Value::as_array) else {
            errors.push(ValidationIssue {
                code: "missing_rows".into(),
                path: est_path,
                message: format!("Estimate missing '{rows_key}' array"),
                source_ref: None,
                expected: None,
                actual: None,
            });
            continue;
        };

        let mut seen_indexes = HashSet::new();
        let mut prev_idx: Option<i64> = None;

        for (r_i, row) in rows.iter().enumerate() {
            total_rows += 1;
            let row_path = format!("{est_path}/{rows_key}/{r_i}");
            let source_ref = extract_source_ref(row, is_compact, default_sheet, default_page);

            let idx_val = row
                .get(if is_compact { "i" } else { "row_index" })
                .and_then(Value::as_i64);
            match idx_val {
                Some(idx) => {
                    if !seen_indexes.insert(idx) {
                        errors.push(ValidationIssue {
                            code: "duplicate_row_index".into(),
                            path: row_path.clone(),
                            message: format!("Duplicate row_index {idx}"),
                            source_ref: source_ref.clone(),
                            expected: None,
                            actual: Some(idx.to_string()),
                        });
                    }
                    if let Some(prev) = prev_idx
                        && idx <= prev
                    {
                        warnings.push(ValidationIssue {
                            code: "non_monotonic_row_index".into(),
                            path: row_path.clone(),
                            message: format!("row_index {idx} is not strictly greater than {prev}"),
                            source_ref: source_ref.clone(),
                            expected: None,
                            actual: Some(idx.to_string()),
                        });
                    }
                    prev_idx = Some(idx);
                }
                None => {
                    errors.push(ValidationIssue {
                        code: "missing_row_index".into(),
                        path: row_path.clone(),
                        message: "Missing integer row_index".into(),
                        source_ref: source_ref.clone(),
                        expected: None,
                        actual: None,
                    });
                }
            }

            let name = row
                .get(if is_compact { "n" } else { "name" })
                .and_then(Value::as_str);
            if name.is_none_or(|s| s.trim().is_empty()) {
                errors.push(ValidationIssue {
                    code: "missing_name".into(),
                    path: row_path.clone(),
                    message: "Row name must be a non-empty string".into(),
                    source_ref: source_ref.clone(),
                    expected: None,
                    actual: None,
                });
            }

            // Validate decimal string formatting and basic line arithmetic (qty * unit_price ~= total).
            let qty_key = if is_compact { "q" } else { "quantity" };
            let cu_key = if is_compact { "cu" } else { "unit_price_curr" };
            let ct_key = if is_compact { "ct" } else { "total_price_curr" };

            let qty = check_decimal(
                row.get(qty_key),
                &format!("{row_path}/{qty_key}"),
                &mut errors,
            );
            let unit_price = check_decimal(
                row.get(cu_key),
                &format!("{row_path}/{cu_key}"),
                &mut errors,
            );
            let total_price = check_decimal(
                row.get(ct_key),
                &format!("{row_path}/{ct_key}"),
                &mut errors,
            );

            let has_modifiers = row
                .get(if is_compact { "md" } else { "modifiers" })
                .and_then(Value::as_array)
                .is_some_and(|a| !a.is_empty());

            if let (Some(q), Some(u), Some(t)) = (qty, unit_price, total_price)
                && !has_modifiers
            {
                match q
                    .checked_mul(u)
                    .and_then(|computed| computed.checked_sub(t).map(|diff| (computed, diff.abs())))
                {
                    Some((computed, delta)) => {
                        let rel_limit = t.abs().checked_mul(rel_tolerance).unwrap_or(Decimal::MAX);
                        if delta > abs_tolerance && delta > rel_limit {
                            let computed_rounded = computed.round_dp(2);
                            let t_rounded = t.round_dp(2);
                            let delta_rounded = delta.round_dp(2);
                            warnings.push(ValidationIssue {
                                code: "row_arithmetic_mismatch".into(),
                                path: format!("{row_path}/{ct_key}"),
                                message: format!(
                                    "qty({q}) * unit_price({u}) = {computed_rounded}, printed total = {t_rounded} (delta {delta_rounded})"
                                ),
                                source_ref,
                                expected: Some(computed_rounded.to_string()),
                                actual: Some(t_rounded.to_string()),
                            });
                        }
                    }
                    None => {
                        errors.push(ValidationIssue {
                            code: "decimal_overflow".into(),
                            path: format!("{row_path}/{ct_key}"),
                            message: format!(
                                "Decimal overflow while checking qty({q}) * unit_price({u}) vs total({t})"
                            ),
                            source_ref,
                            expected: None,
                            actual: Some(t.to_string()),
                        });
                    }
                }
            }
        }

        // Check grand total vs printed total_amount if both exist.
        let total_amount_key = if is_compact { "ta" } else { "total_amount" };
        let totals_key = if is_compact { "tt" } else { "totals" };
        let declared_total = check_decimal(
            est.get(total_amount_key),
            &format!("{est_path}/{total_amount_key}"),
            &mut errors,
        );
        if let Some(totals) = est.get(totals_key).and_then(Value::as_array) {
            let val_key = if is_compact { "v" } else { "value" };
            for (t_idx, t_node) in totals.iter().enumerate() {
                let total_val = check_decimal(
                    t_node.get(val_key),
                    &format!("{est_path}/{totals_key}/{t_idx}/{val_key}"),
                    &mut errors,
                );
                let kind = t_node
                    .get(if is_compact { "k" } else { "kind" })
                    .and_then(Value::as_str);
                if (kind == Some("grand_total") || kind == Some("gt"))
                    && let (Some(decl), Some(gt_val)) = (declared_total, total_val)
                {
                    match decl.checked_sub(gt_val) {
                        Some(diff) => {
                            let delta = diff.abs();
                            if delta > abs_tolerance {
                                let decl_r = decl.round_dp(2);
                                let gt_r = gt_val.round_dp(2);
                                warnings.push(ValidationIssue {
                                    code: "grand_total_mismatch".into(),
                                    path: format!("{est_path}/{total_amount_key}"),
                                    message: format!(
                                        "estimate total_amount ({decl_r}) != totals[grand_total] ({gt_r})"
                                    ),
                                    source_ref: None,
                                    expected: Some(gt_r.to_string()),
                                    actual: Some(decl_r.to_string()),
                                });
                            }
                        }
                        None => {
                            errors.push(ValidationIssue {
                                code: "decimal_overflow".into(),
                                path: format!("{est_path}/{total_amount_key}"),
                                message: format!(
                                    "Decimal overflow comparing total_amount ({decl}) and grand_total ({gt_val})"
                                ),
                                source_ref: None,
                                expected: Some(gt_val.to_string()),
                                actual: Some(decl.to_string()),
                            });
                        }
                    }
                }
            }
        }
    }

    ValidationReport {
        ok: errors.is_empty(),
        detected_format,
        estimate_count: estimates.len(),
        total_rows,
        errors,
        warnings,
    }
}

fn extract_source_ref(
    row: &Value,
    is_compact: bool,
    default_sheet: Option<&str>,
    default_page: Option<i64>,
) -> Option<String> {
    if is_compact {
        if let Some(loc) = row
            .get("loc")
            .and_then(Value::as_str)
            .filter(|s| !s.trim().is_empty())
        {
            return Some(loc.to_string());
        }
        let line = row.get("ln").and_then(Value::as_i64);
        if let Some(sheet) = row
            .get("sh")
            .and_then(Value::as_str)
            .filter(|s| !s.trim().is_empty())
            .or(default_sheet)
        {
            return Some(match line {
                Some(ln) => format!("sheet:{sheet}:row:{ln}"),
                None => format!("sheet:{sheet}"),
            });
        }
        if let Some(page) = row.get("pg").and_then(Value::as_i64).or(default_page) {
            return Some(match line {
                Some(ln) => format!("page:{page}:line:{ln}"),
                None => format!("page:{page}"),
            });
        }
        return line.map(|ln| format!("line:{ln}"));
    }

    row.get("source_location")
        .or_else(|| row.get("source_ref"))
        .and_then(Value::as_str)
        .filter(|s| !s.trim().is_empty())
        .map(str::to_string)
}

fn check_decimal(
    val: Option<&Value>,
    path: &str,
    errors: &mut Vec<ValidationIssue>,
) -> Option<Decimal> {
    let v = val?;
    if v.is_null() {
        return None;
    }
    let Some(s) = v.as_str() else {
        errors.push(ValidationIssue {
            code: "decimal_not_string".into(),
            path: path.to_string(),
            message: "Numeric fields must be encoded as decimal strings (e.g. '1234.56')".into(),
            source_ref: None,
            expected: None,
            actual: None,
        });
        return None;
    };
    if s.contains(',') || s.contains(' ') || s.contains('%') {
        errors.push(ValidationIssue {
            code: "invalid_decimal_format".into(),
            path: path.to_string(),
            message: format!(
                "Invalid decimal string '{s}': use dot separator, no spaces or suffixes"
            ),
            source_ref: None,
            expected: None,
            actual: Some(s.to_string()),
        });
        return None;
    }
    match s.parse::<Decimal>() {
        Ok(num) => Some(num),
        Err(_) => {
            errors.push(ValidationIssue {
                code: "invalid_decimal_parse".into(),
                path: path.to_string(),
                message: format!("Cannot parse decimal '{s}'"),
                source_ref: None,
                expected: None,
                actual: Some(s.to_string()),
            });
            None
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn validates_canonical_and_detects_arithmetic_mismatch() {
        let doc = json!({
            "estimates": [{
                "ordinal": 1,
                "total_amount": "200.00",
                "rows": [
                    {"row_index": 1, "row_type": "item", "name": "Работа 1", "source_location": "sheet:S1:row:2", "quantity": "2", "unit_price_curr": "100.00", "total_price_curr": "200.00"},
                    {"row_index": 2, "row_type": "item", "name": "Работа 2", "source_location": "sheet:S1:row:3", "quantity": "3", "unit_price_curr": "100.00", "total_price_curr": "250.00"}
                ],
                "totals": [
                    {"node_id": "t1", "kind": "grand_total", "value": "200.00"}
                ]
            }]
        });
        let report = validate_value(&doc);
        assert!(report.ok);
        assert_eq!(report.total_rows, 2);
        assert_eq!(report.warnings.len(), 1);
        assert_eq!(report.warnings[0].code, "row_arithmetic_mismatch");

        let diags = to_diagnostics(&report, true);
        assert_eq!(diags.len(), 1);
        assert_eq!(diags[0].rule, "row_arithmetic_mismatch");
        assert_eq!(
            diags[0].json_pointer,
            "/estimates/0/rows/1/total_price_curr"
        );
        assert_eq!(diags[0].source_ref.as_deref(), Some("sheet:S1:row:3"));
        assert_eq!(diags[0].expected.as_deref(), Some("300.00"));
        assert_eq!(diags[0].actual.as_deref(), Some("250.00"));
    }

    #[test]
    fn validates_compact_wire_format_pointers_locations_and_overflow() {
        let doc = json!({
            "e": [{
                "o": 1,
                "sh": "ЛСР",
                "ta": "100.00",
                "r": [
                    {"i": 1, "t": "P", "n": "Позиция", "sr": "50", "ln": 14, "q": "1,5", "cu": "100.00", "ct": "150.00"},
                    {"i": 2, "t": "P", "n": "Огромная", "loc": "page:2:line:9", "q": "79228162514264337593543950335", "cu": "2", "ct": "-1"}
                ],
                "tt": [
                    {"id": "t1", "k": "gt", "v": "100,00"}
                ]
            }]
        });
        let report = validate_value(&doc);
        assert!(!report.ok);
        assert_eq!(report.detected_format, "compact_v3");
        assert!(
            report
                .errors
                .iter()
                .any(|e| e.code == "invalid_decimal_format" && e.path == "/e/0/r/0/q")
        );
        assert!(
            report
                .errors
                .iter()
                .any(|e| e.code == "invalid_decimal_format" && e.path == "/e/0/tt/0/v")
        );
        let overflow = report
            .errors
            .iter()
            .find(|e| e.code == "decimal_overflow")
            .expect("decimal_overflow expected");
        assert_eq!(overflow.path, "/e/0/r/1/ct");
        assert_eq!(overflow.source_ref.as_deref(), Some("page:2:line:9"));
        assert!(
            report
                .errors
                .iter()
                .all(|e| e.source_ref.as_deref() != Some("50"))
        );
    }

    #[test]
    fn supports_envelope_compact_payload_e() {
        let doc = json!({
            "payload": {
                "e": [{
                    "o": 1,
                    "pg": 3,
                    "r": [
                        {"i": 1, "t": "P", "n": "Позиция", "ln": 7, "q": "2", "cu": "10.00", "ct": "99.00"}
                    ]
                }]
            }
        });
        let report = validate_value(&doc);
        assert!(report.ok);
        assert_eq!(report.detected_format, "envelope_compact_v3");
        assert_eq!(report.warnings.len(), 1);
        assert_eq!(report.warnings[0].path, "/payload/e/0/r/0/ct");
        assert_eq!(
            report.warnings[0].source_ref.as_deref(),
            Some("page:3:line:7")
        );
    }
}
