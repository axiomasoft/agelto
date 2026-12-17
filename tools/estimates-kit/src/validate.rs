use std::collections::{HashMap, HashSet};
use std::fs;
use std::io::Read;
use std::path::Path;

use anyhow::{Context, Result};
use rust_decimal::Decimal;
use serde::Serialize;
use serde_json::Value;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ValidationMode {
    Full,
    Slice,
    Repair,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ValidationOptions {
    pub mode: ValidationMode,
    pub allow_empty: bool,
}

impl ValidationOptions {
    pub const fn full() -> Self {
        Self {
            mode: ValidationMode::Full,
            allow_empty: false,
        }
    }

    pub const fn slice() -> Self {
        Self {
            mode: ValidationMode::Slice,
            allow_empty: true,
        }
    }

    pub const fn repair() -> Self {
        Self {
            mode: ValidationMode::Repair,
            allow_empty: false,
        }
    }
}

impl Default for ValidationOptions {
    fn default() -> Self {
        Self::full()
    }
}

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
const MAX_DECIMAL_INT_DEFAULT: usize = 16;
const MAX_DECIMAL_INT_EQUIPMENT: usize = 14;
const MAX_DECIMAL_INT_RATE: usize = 12;
const MAX_DECIMAL_FRAC_DIGITS: usize = 20;

const ISO_4217_CURRENCIES: &[&str] = &[
    "AED", "AFN", "ALL", "AMD", "ANG", "AOA", "ARS", "AUD", "AWG", "AZN", "BAM", "BBD", "BDT",
    "BGN", "BHD", "BIF", "BMD", "BND", "BOB", "BOV", "BRL", "BSD", "BTN", "BWP", "BYN", "BZD",
    "CAD", "CDF", "CHE", "CHF", "CHW", "CLF", "CLP", "CNY", "COP", "COU", "CRC", "CUP", "CVE",
    "CZK", "DJF", "DKK", "DOP", "DZD", "EGP", "ERN", "ETB", "EUR", "FJD", "FKP", "GBP", "GEL",
    "GHS", "GIP", "GMD", "GNF", "GTQ", "GYD", "HKD", "HNL", "HTG", "HUF", "IDR", "ILS", "INR",
    "IQD", "IRR", "ISK", "JMD", "JOD", "JPY", "KES", "KGS", "KHR", "KMF", "KPW", "KRW", "KWD",
    "KYD", "KZT", "LAK", "LBP", "LKR", "LRD", "LSL", "LYD", "MAD", "MDL", "MGA", "MKD", "MMK",
    "MNT", "MOP", "MRU", "MUR", "MVR", "MWK", "MXN", "MXV", "MYR", "MZN", "NAD", "NGN", "NIO",
    "NOK", "NPR", "NZD", "OMR", "PAB", "PEN", "PGK", "PHP", "PKR", "PLN", "PYG", "QAR", "RON",
    "RSD", "RUB", "RWF", "SAR", "SBD", "SCR", "SDG", "SEK", "SGD", "SHP", "SLE", "SOS", "SRD",
    "SSP", "STN", "SVC", "SYP", "SZL", "THB", "TJS", "TMT", "TND", "TOP", "TRY", "TTD", "TWD",
    "TZS", "UAH", "UGX", "USD", "USN", "UYI", "UYU", "UYW", "UZS", "VED", "VES", "VND", "VUV",
    "WST", "XAF", "XAG", "XAU", "XBA", "XBB", "XBC", "XBD", "XCD", "XCG", "XDR", "XOF", "XPD",
    "XPF", "XPT", "XSU", "XUA", "YER", "ZAR", "ZMW", "ZWG", "ZWL",
];

pub fn validate_file(path: &Path, options: ValidationOptions) -> Result<ValidationReport> {
    let file =
        fs::File::open(path).with_context(|| format!("failed to read JSON {}", path.display()))?;
    let raw = read_bounded_utf8(file, MAX_INPUT_BYTES)
        .with_context(|| format!("failed to read JSON {}", path.display()))?;
    validate_str_with_options(&raw, options)
        .with_context(|| format!("invalid JSON in {}", path.display()))
}

pub fn validate_stdin(options: ValidationOptions) -> Result<ValidationReport> {
    let raw = read_bounded_utf8(std::io::stdin(), MAX_INPUT_BYTES)
        .context("failed to read JSON from stdin")?;
    validate_str_with_options(&raw, options).context("invalid JSON on stdin")
}

pub(crate) fn read_bounded_utf8<R: Read>(reader: R, max_bytes: u64) -> Result<String> {
    let mut buf = Vec::new();
    reader
        .take(max_bytes.saturating_add(1))
        .read_to_end(&mut buf)?;
    if buf.len() as u64 > max_bytes {
        anyhow::bail!("JSON input exceeds maximum size of {max_bytes} bytes");
    }
    let mut text = String::from_utf8(buf).context("input is not valid UTF-8")?;
    if text.starts_with('\u{FEFF}') {
        text.drain(..'\u{FEFF}'.len_utf8());
    }
    Ok(text)
}

pub fn validate_str_with_options(
    raw: &str,
    options: ValidationOptions,
) -> Result<ValidationReport> {
    let raw = raw.strip_prefix('\u{FEFF}').unwrap_or(raw);
    let val: Value = serde_json::from_str(raw)?;
    Ok(validate_value_with_options(&val, options))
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

#[cfg(test)]
fn validate_value(root: &Value) -> ValidationReport {
    validate_value_with_options(root, ValidationOptions::full())
}

pub fn validate_value_with_options(root: &Value, options: ValidationOptions) -> ValidationReport {
    let mut errors = Vec::new();
    let mut warnings = Vec::new();

    check_no_null_bytes(root, "", &mut errors);

    // A window carries anchored rows directly. Parent totals may belong to a
    // different window, so the complete tree is checked only after stitching.
    let window = options.mode == ValidationMode::Slice
        && root.get("covered_pages").is_some()
        && root.get("rows").is_some()
        && root.get("estimates").is_none();
    // Support canonical v2/v3 (`estimates[]`), compact wire (`e[]`), and `payload.{estimates,e}[]`.
    let (detected_format, est_prefix, is_compact, estimates_opt) = if window {
        (
            "agelto_window_v1".to_string(),
            "",
            false,
            Some(std::slice::from_ref(root)),
        )
    } else if let Some(arr) = root.get("estimates").and_then(Value::as_array) {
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

    if estimates.is_empty() {
        if !options.allow_empty {
            errors.push(ValidationIssue {
                code: "empty_estimates_array".into(),
                path: est_prefix.into(),
                message: "Estimates array must contain at least one estimate".into(),
                source_ref: None,
                expected: None,
                actual: None,
            });
        }
        return ValidationReport {
            ok: errors.is_empty(),
            detected_format,
            estimate_count: 0,
            total_rows: 0,
            errors,
            warnings,
        };
    }

    let abs_tolerance = Decimal::new(5, 2); // 0.05
    let rel_tolerance = Decimal::new(5, 3); // 0.005
    let mut total_rows = 0usize;
    let mut seen_ordinals = HashSet::new();
    let mut has_non_empty_estimate = false;

    for (est_idx, est) in estimates.iter().enumerate() {
        let est_path = if window {
            String::new()
        } else {
            format!("{est_prefix}/{est_idx}")
        };
        let default_sheet = est.get("sh").and_then(Value::as_str);
        let default_page = est.get("pg").and_then(Value::as_i64);

        let ord_key = if is_compact { "o" } else { "ordinal" };
        if let Some(ord_val) = est.get(ord_key)
            && !ord_val.is_null()
        {
            match ord_val.as_i64() {
                Some(ord) if (1..=32_767).contains(&ord) => {
                    if !seen_ordinals.insert(ord) {
                        errors.push(ValidationIssue {
                            code: "duplicate_estimate_ordinal".into(),
                            path: format!("{est_path}/{ord_key}"),
                            message: format!("Duplicate estimate ordinal {ord}"),
                            source_ref: None,
                            expected: None,
                            actual: Some(ord.to_string()),
                        });
                    }
                }
                _ => {
                    errors.push(ValidationIssue {
                        code: "invalid_estimate_ordinal".into(),
                        path: format!("{est_path}/{ord_key}"),
                        message: "Estimate ordinal must be integer in range 1..=32767".into(),
                        source_ref: None,
                        expected: None,
                        actual: None,
                    });
                }
            }
        }

        let cur_key = if is_compact { "cur" } else { "currency" };
        if let Some(cur_val) = est.get(cur_key)
            && !cur_val.is_null()
        {
            let valid_currency = cur_val
                .as_str()
                .is_some_and(|c| c.len() == 3 && ISO_4217_CURRENCIES.contains(&c));
            if !valid_currency {
                errors.push(ValidationIssue {
                    code: "invalid_currency".into(),
                    path: format!("{est_path}/{cur_key}"),
                    message: "Currency must be valid 3-letter uppercase ISO 4217 code".into(),
                    source_ref: None,
                    expected: None,
                    actual: cur_val.as_str().map(str::to_string),
                });
            }
        }

        validate_int_range_pair(
            est.get(if is_compact { "rs" } else { "source_row_start" }),
            est.get(if is_compact { "re" } else { "source_row_end" }),
            &est_path,
            if is_compact { "rs" } else { "source_row_start" },
            1,
            2_147_483_647,
            "invalid_row_range",
            &mut errors,
        );
        validate_int_range_pair(
            est.get(if is_compact {
                "ps"
            } else {
                "source_page_start"
            }),
            est.get(if is_compact { "pe" } else { "source_page_end" }),
            &est_path,
            if is_compact {
                "ps"
            } else {
                "source_page_start"
            },
            1,
            32_767,
            "invalid_page_range",
            &mut errors,
        );

        let passport_key = if is_compact { "pp" } else { "passport" };
        if let Some(passport) = est.get(passport_key)
            && !passport.is_null()
        {
            validate_passport(
                passport,
                &format!("{est_path}/{passport_key}"),
                is_compact,
                &mut errors,
            );
        }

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

        if rows.is_empty() && options.mode == ValidationMode::Full && !options.allow_empty {
            errors.push(ValidationIssue {
                code: "empty_estimate_rows".into(),
                path: format!("{est_path}/{rows_key}"),
                message: "Estimate rows array cannot be empty in full mode".into(),
                source_ref: None,
                expected: None,
                actual: None,
            });
        }

        let mut seen_indexes = HashSet::new();
        let mut prev_idx: Option<i64> = None;

        for (r_i, envelope) in rows.iter().enumerate() {
            let row = if window { &envelope["row"] } else { envelope };
            total_rows += 1;
            let row_path = format!("{est_path}/{rows_key}/{r_i}");
            let source_ref = extract_source_ref(row, is_compact, default_sheet, default_page);

            if !is_compact
                && envelope
                    .get(if window {
                        "source_anchor"
                    } else {
                        "source_location"
                    })
                    .and_then(Value::as_str)
                    .is_none_or(|s| s.trim().is_empty())
            {
                errors.push(ValidationIssue {
                    code: "missing_source_location".into(),
                    path: format!("{row_path}/source_location"),
                    message: "Canonical row must define non-empty source_location".into(),
                    source_ref: source_ref.clone(),
                    expected: None,
                    actual: None,
                });
            }

            let idx_key = if is_compact { "i" } else { "row_index" };
            let idx_val = row.get(idx_key).and_then(Value::as_i64);
            match idx_val {
                Some(idx) if (i64::from(!window)..=2_147_483_647).contains(&idx) => {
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
                Some(idx) => {
                    errors.push(ValidationIssue {
                        code: "invalid_row_index".into(),
                        path: format!("{row_path}/{idx_key}"),
                        message: format!("row_index {idx} must be in range 1..=2147483647"),
                        source_ref: source_ref.clone(),
                        expected: None,
                        actual: Some(idx.to_string()),
                    });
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

            let row_type = row
                .get(if is_compact { "t" } else { "row_type" })
                .and_then(Value::as_str);
            let res_key = if is_compact { "rs" } else { "resources" };
            let resources_opt = row.get(res_key).and_then(Value::as_array);
            if matches!(
                row_type,
                Some("section_header" | "subsection_header" | "S" | "SH" | "SS")
            ) && resources_opt.is_some_and(|r| !r.is_empty())
            {
                errors.push(ValidationIssue {
                    code: "header_row_has_resources".into(),
                    path: format!("{row_path}/{res_key}"),
                    message: "Section header rows cannot contain resources".into(),
                    source_ref: source_ref.clone(),
                    expected: None,
                    actual: None,
                });
            }

            // Validate decimal string formatting and basic line arithmetic (qty * unit_price ~= total).
            let qty_key = if is_compact { "q" } else { "quantity" };
            let ub_key = if is_compact { "ub" } else { "unit_price_base" };
            let cu_key = if is_compact { "cu" } else { "unit_price_curr" };
            let tb_key = if is_compact { "tb" } else { "total_price_base" };
            let ct_key = if is_compact { "ct" } else { "total_price_curr" };

            let qty = check_decimal(
                row.get(qty_key),
                &format!("{row_path}/{qty_key}"),
                source_ref.as_deref(),
                &mut errors,
            );
            let _unit_price_base = check_decimal(
                row.get(ub_key),
                &format!("{row_path}/{ub_key}"),
                source_ref.as_deref(),
                &mut errors,
            );
            let unit_price = check_decimal(
                row.get(cu_key),
                &format!("{row_path}/{cu_key}"),
                source_ref.as_deref(),
                &mut errors,
            );
            let _total_price_base = check_decimal(
                row.get(tb_key),
                &format!("{row_path}/{tb_key}"),
                source_ref.as_deref(),
                &mut errors,
            );
            let total_price = check_decimal(
                row.get(ct_key),
                &format!("{row_path}/{ct_key}"),
                source_ref.as_deref(),
                &mut errors,
            );

            for (key, max_int) in [
                (
                    if is_compact { "ft" } else { "fot_curr" },
                    MAX_DECIMAL_INT_DEFAULT,
                ),
                (
                    if is_compact { "nt" } else { "nr_amount" },
                    MAX_DECIMAL_INT_DEFAULT,
                ),
                (
                    if is_compact { "st" } else { "sp_amount" },
                    MAX_DECIMAL_INT_DEFAULT,
                ),
                (
                    if is_compact { "nrb" } else { "nr_rate_base" },
                    MAX_DECIMAL_INT_RATE,
                ),
                (
                    if is_compact { "nr" } else { "nr_rate_applied" },
                    MAX_DECIMAL_INT_RATE,
                ),
                (
                    if is_compact { "spb" } else { "sp_rate_base" },
                    MAX_DECIMAL_INT_RATE,
                ),
                (
                    if is_compact { "sr" } else { "sp_rate_applied" },
                    MAX_DECIMAL_INT_RATE,
                ),
                (
                    if is_compact { "nrc" } else { "nr_coeff" },
                    MAX_DECIMAL_INT_DEFAULT,
                ),
                (
                    if is_compact { "spc" } else { "sp_coeff" },
                    MAX_DECIMAL_INT_DEFAULT,
                ),
            ] {
                check_decimal_bounded(
                    row.get(key),
                    &format!("{row_path}/{key}"),
                    source_ref.as_deref(),
                    max_int,
                    &mut errors,
                );
            }

            let iv_key = if is_compact { "iv" } else { "index_value" };
            if let Some(iv_val) = row.get(iv_key)
                && !iv_val.is_null()
                && !is_composite_index_text(iv_val)
            {
                check_decimal(
                    Some(iv_val),
                    &format!("{row_path}/{iv_key}"),
                    source_ref.as_deref(),
                    &mut errors,
                );
            }

            validate_equipment_costs(
                row,
                &row_path,
                source_ref.as_deref(),
                is_compact,
                &mut errors,
            );
            validate_ks3(row, &row_path, source_ref.as_deref(), &mut errors);
            validate_quality(
                row,
                &row_path,
                source_ref.as_deref(),
                is_compact,
                &mut errors,
            );
            validate_modifiers(
                row,
                &row_path,
                source_ref.as_deref(),
                is_compact,
                &mut errors,
            );
            if let Some(resources) = resources_opt {
                validate_resources(
                    resources,
                    &format!("{row_path}/{res_key}"),
                    source_ref.as_deref(),
                    &mut errors,
                );
            }

            let has_modifiers = row
                .get(if is_compact { "md" } else { "modifiers" })
                .and_then(Value::as_array)
                .is_some_and(|a| !a.is_empty());

            if let (Some(q), Some(u), Some(t)) = (qty, unit_price, total_price)
                && !has_modifiers
            {
                check_row_line_arithmetic(
                    q,
                    u,
                    t,
                    &format!("{row_path}/{ct_key}"),
                    source_ref,
                    abs_tolerance,
                    rel_tolerance,
                    &mut errors,
                    &mut warnings,
                );
            }
        }

        // Check grand total vs printed total_amount and validate totals tree.
        let total_amount_key = if is_compact { "ta" } else { "total_amount" };
        let totals_key = if is_compact { "tt" } else { "totals" };
        let declared_total = check_decimal(
            est.get(total_amount_key),
            &format!("{est_path}/{total_amount_key}"),
            None,
            &mut errors,
        );
        let totals_opt = est.get(totals_key).and_then(Value::as_array);
        if let Some(totals) = totals_opt {
            if !window {
                validate_totals_tree(
                    totals,
                    &format!("{est_path}/{totals_key}"),
                    is_compact,
                    &mut errors,
                );
            }
            let val_key = if is_compact { "v" } else { "value" };
            for (t_idx, t_node) in totals.iter().enumerate() {
                let total_val = check_decimal(
                    t_node.get(val_key),
                    &format!("{est_path}/{totals_key}/{t_idx}/{val_key}"),
                    None,
                    &mut errors,
                );
                let rate_key = if is_compact { "rt" } else { "rate" };
                check_decimal_bounded(
                    t_node.get(rate_key),
                    &format!("{est_path}/{totals_key}/{t_idx}/{rate_key}"),
                    None,
                    MAX_DECIMAL_INT_RATE,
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

        let has_total_amount = est
            .get(total_amount_key)
            .and_then(Value::as_str)
            .is_some_and(|s| !s.trim().is_empty());
        if !rows.is_empty() || totals_opt.is_some_and(|t| !t.is_empty()) || has_total_amount {
            has_non_empty_estimate = true;
        }
    }

    if options.mode == ValidationMode::Repair && !options.allow_empty && !has_non_empty_estimate {
        errors.push(ValidationIssue {
            code: "empty_estimate".into(),
            path: est_prefix.into(),
            message: "Estimate has no rows, totals, or total_amount".into(),
            source_ref: None,
            expected: None,
            actual: None,
        });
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

#[allow(clippy::too_many_arguments)]
fn check_row_line_arithmetic(
    q: Decimal,
    u: Decimal,
    t: Decimal,
    path: &str,
    source_ref: Option<String>,
    abs_tolerance: Decimal,
    rel_tolerance: Decimal,
    errors: &mut Vec<ValidationIssue>,
    warnings: &mut Vec<ValidationIssue>,
) {
    match q
        .checked_mul(u)
        .and_then(|computed| computed.checked_sub(t).map(|diff| (computed, diff.abs())))
    {
        Some((computed, delta)) => {
            let Some(rel_limit) = t.abs().checked_mul(rel_tolerance) else {
                errors.push(ValidationIssue {
                    code: "arithmetic_overflow".into(),
                    path: path.to_string(),
                    message: format!(
                        "Decimal overflow computing relative tolerance for total({t})"
                    ),
                    source_ref,
                    expected: None,
                    actual: Some(t.to_string()),
                });
                return;
            };
            if delta > abs_tolerance && delta > rel_limit {
                let computed_rounded = computed.round_dp(2);
                let t_rounded = t.round_dp(2);
                let delta_rounded = delta.round_dp(2);
                warnings.push(ValidationIssue {
                    code: "row_arithmetic_mismatch".into(),
                    path: path.to_string(),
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
                path: path.to_string(),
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

fn check_no_null_bytes(val: &Value, path: &str, errors: &mut Vec<ValidationIssue>) {
    match val {
        Value::String(s) => {
            if s.contains('\0') {
                errors.push(ValidationIssue {
                    code: "null_byte_in_string".into(),
                    path: if path.is_empty() {
                        "/".into()
                    } else {
                        path.to_string()
                    },
                    message: "String value contains forbidden NUL byte".into(),
                    source_ref: None,
                    expected: None,
                    actual: None,
                });
            }
        }
        Value::Array(items) => {
            for (idx, item) in items.iter().enumerate() {
                check_no_null_bytes(item, &format!("{path}/{idx}"), errors);
            }
        }
        Value::Object(map) => {
            for (k, v) in map {
                if k.contains('\0') {
                    errors.push(ValidationIssue {
                        code: "null_byte_in_string".into(),
                        path: format!("{path}/{k}"),
                        message: "Object key contains forbidden NUL byte".into(),
                        source_ref: None,
                        expected: None,
                        actual: None,
                    });
                }
                check_no_null_bytes(v, &format!("{path}/{k}"), errors);
            }
        }
        _ => {}
    }
}

#[allow(clippy::too_many_arguments)]
fn validate_int_range_pair(
    start_val: Option<&Value>,
    end_val: Option<&Value>,
    est_path: &str,
    field_name: &str,
    min: i64,
    max: i64,
    code: &str,
    errors: &mut Vec<ValidationIssue>,
) {
    let parsed_start = match start_val {
        Some(v) if !v.is_null() => match v.as_i64() {
            Some(n) if (min..=max).contains(&n) => Some(n),
            _ => {
                errors.push(ValidationIssue {
                    code: code.into(),
                    path: format!("{est_path}/{field_name}"),
                    message: format!("Expected integer in range {min}..={max}"),
                    source_ref: None,
                    expected: None,
                    actual: None,
                });
                None
            }
        },
        _ => None,
    };
    let parsed_end = match end_val {
        Some(v) if !v.is_null() => match v.as_i64() {
            Some(n) if (min..=max).contains(&n) => Some(n),
            _ => {
                errors.push(ValidationIssue {
                    code: code.into(),
                    path: est_path.to_string(),
                    message: format!("Expected range end integer in range {min}..={max}"),
                    source_ref: None,
                    expected: None,
                    actual: None,
                });
                None
            }
        },
        _ => None,
    };
    if let (Some(s), Some(e)) = (parsed_start, parsed_end)
        && e < s
    {
        errors.push(ValidationIssue {
            code: code.into(),
            path: est_path.to_string(),
            message: format!("Range end ({e}) must be >= start ({s})"),
            source_ref: None,
            expected: None,
            actual: None,
        });
    }
}

fn validate_passport(
    passport: &Value,
    path: &str,
    is_compact: bool,
    errors: &mut Vec<ValidationIssue>,
) {
    let us_key = if is_compact { "us" } else { "unit_scale_rub" };
    if let Some(us_val) = passport.get(us_key)
        && !us_val.is_null()
        && !matches!(us_val.as_i64(), Some(1 | 1000))
    {
        errors.push(ValidationIssue {
            code: "invalid_unit_scale_rub".into(),
            path: format!("{path}/{us_key}"),
            message: "unit_scale_rub must be 1 or 1000".into(),
            source_ref: None,
            expected: None,
            actual: None,
        });
    }

    let by_key = if is_compact { "by" } else { "base_year" };
    if let Some(by_val) = passport.get(by_key)
        && !by_val.is_null()
        && !by_val.as_i64().is_some_and(|y| (1900..=2100).contains(&y))
    {
        errors.push(ValidationIssue {
            code: "invalid_base_year".into(),
            path: format!("{path}/{by_key}"),
            message: "base_year must be in range 1900..=2100".into(),
            source_ref: None,
            expected: None,
            actual: None,
        });
    }

    let re_key = if is_compact { "re" } else { "rows_expected" };
    if let Some(re_val) = passport.get(re_key)
        && !re_val.is_null()
        && !re_val
            .as_i64()
            .is_some_and(|n| (0..=2_147_483_647).contains(&n))
    {
        errors.push(ValidationIssue {
            code: "invalid_rows_expected".into(),
            path: format!("{path}/{re_key}"),
            message: "rows_expected must be integer in range 0..=2147483647".into(),
            source_ref: None,
            expected: None,
            actual: None,
        });
    }

    let vr_key = if is_compact { "vr" } else { "vat_rate" };
    if let Some(vat_dec) = check_decimal(
        passport.get(vr_key),
        &format!("{path}/{vr_key}"),
        None,
        errors,
    ) && (vat_dec < Decimal::ZERO || vat_dec > Decimal::new(100, 0))
    {
        errors.push(ValidationIssue {
            code: "invalid_vat_rate".into(),
            path: format!("{path}/{vr_key}"),
            message: "vat_rate must be in range 0..=100".into(),
            source_ref: None,
            expected: None,
            actual: Some(vat_dec.to_string()),
        });
    }

    for (key, max_int) in [
        (
            if is_compact {
                "ivc"
            } else {
                "input_vat_compensation_amount"
            },
            MAX_DECIMAL_INT_DEFAULT,
        ),
        (
            if is_compact {
                "lhw"
            } else {
                "labor_hours_workers"
            },
            MAX_DECIMAL_INT_DEFAULT,
        ),
        (
            if is_compact {
                "lhm"
            } else {
                "labor_hours_machinists"
            },
            MAX_DECIMAL_INT_DEFAULT,
        ),
    ] {
        check_decimal_bounded(
            passport.get(key),
            &format!("{path}/{key}"),
            None,
            max_int,
            errors,
        );
    }

    let date_keys = if is_compact {
        ["fd", "dd", "ps", "pe", "cd"]
    } else {
        [
            "frsn_date",
            "document_date",
            "period_start",
            "period_end",
            "contract_date",
        ]
    };
    for key in date_keys {
        if let Some(date_val) = passport.get(key)
            && !date_val.is_null()
            && !date_val.as_str().is_some_and(is_valid_iso_date)
        {
            errors.push(ValidationIssue {
                code: "invalid_passport_date".into(),
                path: format!("{path}/{key}"),
                message: "Passport date must be valid calendar YYYY-MM-DD".into(),
                source_ref: None,
                expected: None,
                actual: date_val.as_str().map(str::to_string),
            });
        }
    }
}

fn is_valid_iso_date(s: &str) -> bool {
    let bytes = s.as_bytes();
    if bytes.len() != 10 || bytes[4] != b'-' || bytes[7] != b'-' {
        return false;
    }
    let Ok(year) = s[0..4].parse::<u32>() else {
        return false;
    };
    let Ok(month) = s[5..7].parse::<u32>() else {
        return false;
    };
    let Ok(day) = s[8..10].parse::<u32>() else {
        return false;
    };
    if !bytes[0..4].iter().all(u8::is_ascii_digit)
        || !bytes[5..7].iter().all(u8::is_ascii_digit)
        || !bytes[8..10].iter().all(u8::is_ascii_digit)
    {
        return false;
    }
    let max_day = match month {
        1 | 3 | 5 | 7 | 8 | 10 | 12 => 31,
        4 | 6 | 9 | 11 => 30,
        2 => {
            let leap = (year % 4 == 0 && year % 100 != 0) || (year % 400 == 0);
            if leap { 29 } else { 28 }
        }
        _ => return false,
    };
    (1..=max_day).contains(&day)
}

fn validate_equipment_costs(
    row: &Value,
    row_path: &str,
    source_ref: Option<&str>,
    is_compact: bool,
    errors: &mut Vec<ValidationIssue>,
) {
    if let Some(eq) = row.get(if is_compact { "eq" } else { "equipment_costs" })
        && !eq.is_null()
    {
        for (short, long) in [("tc", "transport_cost"), ("zc", "zsr_cost")] {
            let key = if eq.get(short).is_some() { short } else { long };
            check_decimal_bounded(
                eq.get(key),
                &format!("{row_path}/equipment_costs/{key}"),
                source_ref,
                MAX_DECIMAL_INT_EQUIPMENT,
                errors,
            );
        }
    }
    if is_compact {
        for key in ["tc", "zc"] {
            check_decimal_bounded(
                row.get(key),
                &format!("{row_path}/{key}"),
                source_ref,
                MAX_DECIMAL_INT_EQUIPMENT,
                errors,
            );
        }
    }
}

fn validate_ks3(
    row: &Value,
    row_path: &str,
    source_ref: Option<&str>,
    errors: &mut Vec<ValidationIssue>,
) {
    let ks3 = row.get("ks3_amounts").or_else(|| row.get("ks3"));
    let Some(val) = ks3 else {
        return;
    };
    if val.is_null() {
        return;
    }
    if let Some(arr) = val.as_array() {
        for (i, item) in arr.iter().enumerate() {
            check_decimal(
                Some(item),
                &format!("{row_path}/ks3/{i}"),
                source_ref,
                errors,
            );
        }
    } else if val.is_object() {
        for key in [
            "since_start",
            "since_year_start",
            "reporting_period",
            "ss",
            "sy",
            "rp",
        ] {
            check_decimal(
                val.get(key),
                &format!("{row_path}/ks3/{key}"),
                source_ref,
                errors,
            );
        }
    }
}

fn validate_quality(
    row: &Value,
    row_path: &str,
    source_ref: Option<&str>,
    is_compact: bool,
    errors: &mut Vec<ValidationIssue>,
) {
    let ql = row.get(if is_compact { "ql" } else { "quality" });
    let Some(val) = ql else {
        return;
    };
    if val.is_null() {
        return;
    }
    let fields_key = if is_compact { "f" } else { "fields" };
    let fields = val.get(fields_key).and_then(Value::as_array);
    let valid = fields.is_some_and(|arr| {
        !arr.is_empty()
            && arr
                .iter()
                .all(|item| item.as_str().is_some_and(|s| !s.trim().is_empty()))
    });
    if !valid {
        errors.push(ValidationIssue {
            code: "invalid_quality_fields".into(),
            path: format!("{row_path}/quality/{fields_key}"),
            message: "quality.fields must be non-empty list of non-empty field names".into(),
            source_ref: source_ref.map(str::to_string),
            expected: None,
            actual: None,
        });
    }
}

fn validate_modifiers(
    row: &Value,
    row_path: &str,
    source_ref: Option<&str>,
    is_compact: bool,
    errors: &mut Vec<ValidationIssue>,
) {
    let md_key = if is_compact { "md" } else { "modifiers" };
    let Some(mods) = row.get(md_key).and_then(Value::as_array) else {
        return;
    };
    for (idx, m) in mods.iter().enumerate() {
        let val = if m.is_array() {
            m.get(1)
        } else {
            m.get("v").or_else(|| m.get("value"))
        };
        if let Some(s) = val.and_then(Value::as_str)
            && is_numeric_looking(s)
        {
            check_decimal(
                val,
                &format!("{row_path}/{md_key}/{idx}"),
                source_ref,
                errors,
            );
        }
    }
}

fn validate_resources(
    resources: &[Value],
    res_path: &str,
    source_ref: Option<&str>,
    errors: &mut Vec<ValidationIssue>,
) {
    for (idx, res) in resources.iter().enumerate() {
        let item_path = format!("{res_path}/{idx}");
        if let Some(arr) = res.as_array() {
            // Tuple form: [type, code, name, unit, qty, price_curr, price_base?, is_deductible?]
            if arr
                .get(2)
                .and_then(Value::as_str)
                .is_none_or(|s| s.trim().is_empty())
            {
                errors.push(ValidationIssue {
                    code: "missing_resource_name".into(),
                    path: format!("{item_path}/2"),
                    message: "Resource name must be non-empty string".into(),
                    source_ref: source_ref.map(str::to_string),
                    expected: None,
                    actual: None,
                });
            }
            for (slot, _label) in [(4, "quantity"), (5, "price_curr"), (6, "price_base")] {
                check_decimal(
                    arr.get(slot),
                    &format!("{item_path}/{slot}"),
                    source_ref,
                    errors,
                );
            }
            continue;
        }

        let name = res
            .get("n")
            .or_else(|| res.get("name"))
            .and_then(Value::as_str);
        if name.is_none_or(|s| s.trim().is_empty()) {
            errors.push(ValidationIssue {
                code: "missing_resource_name".into(),
                path: format!("{item_path}/name"),
                message: "Resource name must be non-empty string".into(),
                source_ref: source_ref.map(str::to_string),
                expected: None,
                actual: None,
            });
        }
        for (short, long, max_int) in [
            ("q", "quantity", MAX_DECIMAL_INT_DEFAULT),
            ("pb", "price_base", MAX_DECIMAL_INT_DEFAULT),
            ("pc", "price_curr", MAX_DECIMAL_INT_DEFAULT),
            ("tc", "transport_cost", MAX_DECIMAL_INT_EQUIPMENT),
            ("zc", "zsr_cost", MAX_DECIMAL_INT_EQUIPMENT),
        ] {
            let key = if res.get(short).is_some() {
                short
            } else {
                long
            };
            check_decimal_bounded(
                res.get(key),
                &format!("{item_path}/{key}"),
                source_ref,
                max_int,
                errors,
            );
        }
        let iv_val = res.get("iv").or_else(|| res.get("index_value"));
        if let Some(iv) = iv_val
            && !iv.is_null()
            && !is_composite_index_text(iv)
        {
            check_decimal(
                Some(iv),
                &format!("{item_path}/index_value"),
                source_ref,
                errors,
            );
        }
    }
}

fn validate_totals_tree(
    totals: &[Value],
    totals_path: &str,
    is_compact: bool,
    errors: &mut Vec<ValidationIssue>,
) {
    let mut parents: Vec<(String, Option<String>, usize)> = Vec::with_capacity(totals.len());
    let mut ids = HashSet::new();

    for (idx, node) in totals.iter().enumerate() {
        let id = node
            .get(if is_compact { "id" } else { "node_id" })
            .and_then(Value::as_str)
            .map(str::to_string);
        let parent_id = node
            .get(if is_compact { "pid" } else { "parent_id" })
            .and_then(Value::as_str)
            .map(str::to_string);
        let ch_key = if is_compact { "ch" } else { "chapter_number" };
        if let Some(ch_val) = node.get(ch_key)
            && !ch_val.is_null()
            && !ch_val.as_i64().is_some_and(|c| (1..=32_767).contains(&c))
        {
            errors.push(ValidationIssue {
                code: "invalid_totals_chapter".into(),
                path: format!("{totals_path}/{idx}/{ch_key}"),
                message: "Totals chapter_number must be integer in range 1..=32767".into(),
                source_ref: None,
                expected: None,
                actual: None,
            });
        }
        if let Some(id_str) = id {
            if !ids.insert(id_str.clone()) {
                errors.push(ValidationIssue {
                    code: "duplicate_totals_node_id".into(),
                    path: format!("{totals_path}/{idx}"),
                    message: format!("Duplicate totals node_id '{id_str}'"),
                    source_ref: None,
                    expected: None,
                    actual: Some(id_str.clone()),
                });
            }
            parents.push((id_str, parent_id, idx));
        }
    }

    // O(1) parent lookup: a linear `find` per step made deep chains O(n^2) per node
    // (a 64 MiB payload could stall the validator). First occurrence wins, as before.
    let mut parent_of: HashMap<&str, Option<&str>> = HashMap::with_capacity(parents.len());
    for (id, parent, _) in &parents {
        parent_of.entry(id.as_str()).or_insert(parent.as_deref());
    }

    // Cache failing chains too. Each cycle member reports itself as the first
    // repeated node, while a path leading into the cycle reports its entry.
    #[derive(Clone, Copy)]
    enum Chain<'a> {
        Root,
        Missing(&'a str),
        Cycle(&'a str),
    }
    let mut resolved = HashMap::with_capacity(parents.len());
    for (start_id, _, idx) in &parents {
        let mut curr = start_id.as_str();
        let mut path = Vec::new();
        let mut seen = HashSet::new();
        let result = loop {
            if let Some(&known) = resolved.get(curr) {
                break known;
            }
            if !seen.insert(curr) {
                for &member in path.iter().rev() {
                    resolved.insert(member, Chain::Cycle(member));
                    if member == curr {
                        break;
                    }
                }
                break Chain::Cycle(curr);
            }
            path.push(curr);
            match parent_of.get(curr) {
                Some(Some(parent)) => curr = parent,
                Some(None) => break Chain::Root,
                None => break Chain::Missing(curr),
            }
        };
        for node in path {
            resolved.entry(node).or_insert(result);
        }
        let (actual, message) = match result {
            Chain::Root => continue,
            Chain::Cycle(id) => (
                id,
                format!("Totals tree contains a cycle involving node_id '{id}'"),
            ),
            Chain::Missing(id) => (
                id,
                format!("Totals node references unknown parent_id '{id}'"),
            ),
        };
        errors.push(ValidationIssue {
            code: "totals_tree_cycle_or_missing_parent".into(),
            path: format!("{totals_path}/{idx}"),
            message,
            source_ref: None,
            expected: None,
            actual: Some(actual.to_owned()),
        });
    }
}

fn is_numeric_looking(s: &str) -> bool {
    let t = s.trim();
    if t.is_empty() {
        return false;
    }
    let body = t.strip_prefix('-').unwrap_or(t);
    !body.is_empty() && body.bytes().all(|b| b.is_ascii_digit() || b == b'.')
}

fn is_composite_index_text(v: &Value) -> bool {
    let Some(s) = v.as_str() else {
        return false;
    };
    let trimmed = s.trim();
    trimmed.is_empty() || trimmed.contains(';') || trimmed.contains('/') || trimmed.contains(',')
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
    source_ref: Option<&str>,
    errors: &mut Vec<ValidationIssue>,
) -> Option<Decimal> {
    check_decimal_bounded(val, path, source_ref, MAX_DECIMAL_INT_DEFAULT, errors)
}

fn check_decimal_bounded(
    val: Option<&Value>,
    path: &str,
    source_ref: Option<&str>,
    max_int_digits: usize,
    errors: &mut Vec<ValidationIssue>,
) -> Option<Decimal> {
    let v = val?;
    if v.is_null() {
        return None;
    }
    let source_ref = source_ref.map(str::to_string);
    let Some(s) = v.as_str() else {
        errors.push(ValidationIssue {
            code: "decimal_not_string".into(),
            path: path.to_string(),
            message: "Numeric fields must be encoded as decimal strings (e.g. '1234.56')".into(),
            source_ref,
            expected: None,
            actual: None,
        });
        return None;
    };
    if s.contains(',') || s.contains('%') || s.chars().any(char::is_whitespace) {
        errors.push(ValidationIssue {
            code: "invalid_decimal_format".into(),
            path: path.to_string(),
            message: format!(
                "Invalid decimal string '{s}': use dot separator, no spaces or suffixes"
            ),
            source_ref,
            expected: None,
            actual: Some(s.to_string()),
        });
        return None;
    }
    let unsigned = s.strip_prefix('-').unwrap_or(s);
    let mut parts = unsigned.split('.');
    let int_part = parts.next().unwrap_or("");
    let frac_part = parts.next();
    if parts.next().is_some()
        || int_part.is_empty()
        || !int_part.bytes().all(|b| b.is_ascii_digit())
        || frac_part.is_some_and(|f| {
            f.is_empty()
                || f.len() > MAX_DECIMAL_FRAC_DIGITS
                || !f.bytes().all(|b| b.is_ascii_digit())
        })
    {
        errors.push(ValidationIssue {
            code: "invalid_decimal_parse".into(),
            path: path.to_string(),
            message: format!("Cannot parse decimal '{s}'"),
            source_ref,
            expected: None,
            actual: Some(s.to_string()),
        });
        return None;
    }
    if int_part.len() > max_int_digits {
        errors.push(ValidationIssue {
            code: "decimal_exceeds_precision".into(),
            path: path.to_string(),
            message: format!(
                "Integer digits ({}) exceed DB limit of {max_int_digits} digits",
                int_part.len()
            ),
            source_ref,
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
                source_ref,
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
    fn totals_tree_preserves_each_cycle_entry_and_missing_parent() {
        let nodes = [
            json!({"id":"a","pid":"b"}),
            json!({"id":"b","pid":"c"}),
            json!({"id":"c","pid":"b"}),
            json!({"id":"d","pid":"c"}),
            json!({"id":"e","pid":"missing"}),
            json!({"id":"f","pid":"e"}),
            json!({"id":"root"}),
            json!({"id":"ok","pid":"root"}),
        ];
        let mut errors = Vec::new();
        validate_totals_tree(&nodes, "/tt", true, &mut errors);
        let actual: Vec<_> = errors
            .iter()
            .map(|e| e.actual.as_deref().unwrap())
            .collect();
        assert_eq!(actual, ["b", "b", "c", "c", "missing", "missing"]);
    }

    #[test]
    fn slice_accepts_anchored_rows_without_a_document_footer() {
        let mut window = json!({"covered_pages":[0],"rows":[{
            "source_anchor":"page:0:line:0","page_index":0,"estimate_ordinal":1,
            "row":{"row_type":"item","name":"Работа","row_index":0}
        }],"totals":[]});
        let report = validate_value_with_options(&window, ValidationOptions::slice());
        assert!(report.ok, "{:?}", report.errors);
        assert_eq!(report.total_rows, 1);
        assert!(!validate_value(&window).ok);
        window["rows"][0]["source_anchor"] = json!("");
        assert!(!validate_value_with_options(&window, ValidationOptions::slice()).ok);
    }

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
                    {"i": 2, "t": "P", "n": "Огромная", "loc": "page:2:line:9", "q": "9999999999999999", "cu": "9999999999999999", "ct": "-1"}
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

    #[test]
    fn read_bounded_utf8_strips_bom_and_rejects_oversized_or_invalid_utf8() {
        let with_bom = b"\xEF\xBB\xBF{\"estimates\":[]}";
        let parsed = read_bounded_utf8(&with_bom[..], 1024).unwrap();
        assert_eq!(parsed, "{\"estimates\":[]}");
        assert!(
            validate_str_with_options(
                &String::from_utf8_lossy(with_bom),
                ValidationOptions::slice()
            )
            .unwrap()
            .ok
        );

        let oversized = b"0123456789";
        let err = read_bounded_utf8(&oversized[..], 5).unwrap_err();
        assert!(err.to_string().contains("exceeds maximum size"));

        let bad_utf8 = [0xFFu8, 0xFE, 0xFD];
        let err = read_bounded_utf8(&bad_utf8[..], 64).unwrap_err();
        assert!(err.to_string().contains("not valid UTF-8"));
    }

    #[test]
    fn enforces_empty_rules_by_validation_mode() {
        let empty_est = json!({"estimates": []});
        assert!(!validate_value(&empty_est).ok);
        assert!(!validate_value_with_options(&empty_est, ValidationOptions::repair()).ok);
        let slice_est = validate_value_with_options(&empty_est, ValidationOptions::slice());
        assert!(slice_est.ok);
        assert_eq!(slice_est.estimate_count, 0);

        let empty_rows_skeleton = json!({
            "estimates": [{
                "ordinal": 1,
                "rows": [],
                "totals": [],
                "total_amount": null
            }]
        });
        assert!(!validate_value(&empty_rows_skeleton).ok);
        assert!(!validate_value_with_options(&empty_rows_skeleton, ValidationOptions::repair()).ok);
        let slice_skeleton =
            validate_value_with_options(&empty_rows_skeleton, ValidationOptions::slice());
        assert!(slice_skeleton.ok);

        let with_total_only = json!({
            "estimates": [{
                "ordinal": 1,
                "total_amount": "100.00",
                "rows": [],
                "totals": []
            }]
        });
        assert!(!validate_value(&with_total_only).ok);
        assert!(validate_value_with_options(&with_total_only, ValidationOptions::repair()).ok);
        assert!(validate_value_with_options(&with_total_only, ValidationOptions::slice()).ok);
    }

    #[test]
    fn preserves_source_ref_in_decimal_diagnostics_and_checks_row_index_and_grand_total() {
        let doc = json!({
            "estimates": [{
                "ordinal": 1,
                "total_amount": "500.00",
                "rows": [
                    {
                        "row_index": 5,
                        "name": "Строка 1",
                        "source_location": "sheet:S1:row:10",
                        "quantity": 2,
                        "unit_price_curr": "10,50",
                        "total_price_curr": "abc"
                    },
                    {
                        "row_index": 5,
                        "name": "Строка 2",
                        "source_location": "sheet:S1:row:11",
                        "quantity": "1",
                        "unit_price_curr": "10.00",
                        "total_price_curr": "10.00"
                    },
                    {
                        "row_index": 3,
                        "name": "Строка 3",
                        "source_location": "sheet:S1:row:12",
                        "quantity": "1",
                        "unit_price_curr": "10.00",
                        "total_price_curr": "10.00"
                    }
                ],
                "totals": [
                    {"kind": "grand_total", "value": "450.00"}
                ]
            }]
        });

        let report = validate_value(&doc);
        assert!(!report.ok);

        let diags = to_diagnostics(&report, true);
        for (rule, ptr) in [
            ("decimal_not_string", "/estimates/0/rows/0/quantity"),
            (
                "invalid_decimal_format",
                "/estimates/0/rows/0/unit_price_curr",
            ),
            (
                "invalid_decimal_parse",
                "/estimates/0/rows/0/total_price_curr",
            ),
        ] {
            let d = diags
                .iter()
                .find(|d| d.rule == rule && d.json_pointer == ptr)
                .unwrap_or_else(|| panic!("missing diagnostic {rule} at {ptr}"));
            assert_eq!(d.source_ref.as_deref(), Some("sheet:S1:row:10"));
        }

        assert!(
            report
                .errors
                .iter()
                .any(|e| e.code == "duplicate_row_index" && e.path == "/estimates/0/rows/1")
        );
        assert_eq!(
            report
                .warnings
                .iter()
                .filter(|w| w.code == "non_monotonic_row_index")
                .count(),
            2
        );
        assert!(
            report
                .warnings
                .iter()
                .any(|w| w.code == "grand_total_mismatch" && w.path == "/estimates/0/total_amount")
        );
    }

    #[test]
    fn reports_arithmetic_overflow_when_rel_tolerance_overflows() {
        let mut errors = Vec::new();
        let mut warnings = Vec::new();
        check_row_line_arithmetic(
            Decimal::ONE,
            Decimal::ONE,
            Decimal::MAX,
            "/estimates/0/rows/0/total_price_curr",
            Some("sheet:S1:row:2".to_string()),
            Decimal::new(5, 2),
            Decimal::new(5, 3),
            &mut errors,
            &mut warnings,
        );
        assert!(
            errors.iter().any(|e| e.code == "arithmetic_overflow"
                && e.source_ref.as_deref() == Some("sheet:S1:row:2"))
                || warnings.iter().any(|w| w.code == "row_arithmetic_mismatch"),
            "expected arithmetic_overflow or row_arithmetic_mismatch"
        );
    }

    #[test]
    fn cross_language_golden_fixtures_match_php_contract() {
        let fixture_path = Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("../../tests/Fixtures/Procurement/Extraction/contract-parity-golden.json");
        let raw = fs::read_to_string(&fixture_path).unwrap_or_else(|e| {
            panic!(
                "failed to read golden fixture {}: {e}",
                fixture_path.display()
            )
        });
        let parsed: Value = serde_json::from_str(&raw).expect("valid golden JSON");
        let cases = parsed["cases"].as_array().expect("golden cases array");
        assert!(!cases.is_empty());

        for case in cases {
            let id = case["id"].as_str().unwrap();
            let mode = match case["mode"].as_str().unwrap() {
                "full" => ValidationOptions::full(),
                "slice" => ValidationOptions::slice(),
                "repair" => ValidationOptions::repair(),
                other => panic!("unknown golden mode {other} in case {id}"),
            };
            let expected_valid = case["expected_valid"].as_bool().unwrap();
            let report = validate_value_with_options(&case["payload"], mode);
            assert_eq!(
                report.ok, expected_valid,
                "golden case '{id}' (mode {:?}) verdict mismatch: errors={:?}",
                mode.mode, report.errors
            );
        }
    }
}
