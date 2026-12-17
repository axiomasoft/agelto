use regex::Regex;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};

struct Position {
    number: String,
    start: usize,
    end: usize,
    total: bool,
    resources: bool,
    section: Option<usize>,
}

#[derive(Default)]
struct Manifest {
    entries: Vec<Value>,
    uncertain: bool,
}

impl Manifest {
    fn push(&mut self, p: Position, key: &str, index: usize, pdf: bool) {
        let prefix = if pdf {
            format!("page:{index}:line:")
        } else {
            format!("sheet:{index}:row:")
        };
        let anchor = format!("{prefix}{}", p.start);
        let end = format!("{prefix}{}", p.end);
        let mut span = if pdf {
            json!({"page_start":index,"page_end":index,"line_start":p.start,"line_end":p.end})
        } else {
            json!({"row_start":p.start,"row_end":p.end})
        };
        span["start_anchor"] = json!(anchor);
        span["end_anchor"] = json!(end);
        self.entries.push(json!({
            "position_id":self.entries.len(), "container_key":key,"section_hint":p.section,
            "source_position_number":p.number,"source_span":span,"anchor":anchor,
            "total_anchor":p.total.then_some(end),"has_resources_hint":p.resources,
            "evidence":if p.total {"position_total"} else {"numbered_row"}
        }));
    }

    fn finish(self, text: &str) -> Value {
        json!({"schema_version":1,"algorithm_version":"positions-v1",
            "representation_hash":format!("{:x}",Sha256::digest(text.as_bytes())),
            "confidence":if self.entries.is_empty() {"unknown"} else if self.uncertain {"estimated"} else {"exact"},
            "total_positions":self.entries.len(),"entries":self.entries})
    }
}

/// Mirrors `DeterministicSpreadsheetEstimateParser::unescapeTextGridCell`: only `\\`, `\n`,
/// `\r` and `\t` are escape sequences; any other backslash is kept literally.
fn unescape_cell(cell: &str) -> String {
    if !cell.contains('\\') {
        return cell.to_owned();
    }
    let mut out = String::with_capacity(cell.len());
    let mut chars = cell.chars().peekable();
    while let Some(ch) = chars.next() {
        if ch != '\\' {
            out.push(ch);
            continue;
        }
        match chars.peek().copied() {
            Some('\\') => out.push('\\'),
            Some('n' | 'r') => out.push('\n'),
            Some('t') => out.push('\t'),
            _ => {
                out.push('\\');
                continue;
            }
        }
        chars.next();
    }
    out
}

pub fn grid(text: &str) -> Value {
    let mut m = Manifest::default();
    // escaped_v1 stores multi-line cells as `\n`; without decoding, a wrapped
    // "Всего по\nпозиции" would not close the position and the Rust manifest
    // would diverge from the PHP fallback (PositionManifestBuilder::grid).
    let escaped = text
        .lines()
        .any(|line| line.trim() == "## TEXT_GRID_FORMAT: escaped_v1");
    let number = Regex::new(r"^[0-9]{1,8}(?:[./-][0-9]{1,6})?[а-яА-Яa-zA-Z]?$").unwrap();
    let boundary = Regex::new(r"^(?:под)?раздел\b|^глава\b").unwrap();
    let total = Regex::new(r"^(?:итого|всего)\s+по\s+позици[иею]\b").unwrap();
    let Some(sheets) = text
        .strip_prefix("## SHEET: ")
        .or_else(|| text.split_once("\n## SHEET: ").map(|(_, rest)| rest))
    else {
        return m.finish(text);
    };
    for (sheet, block) in sheets.split("\n## SHEET: ").enumerate() {
        let mut rows = block.lines();
        let key = format!("sheet:{}", rows.next().unwrap_or("").trim());
        let mut open: Option<Position> = None;
        let mut section = None;
        let mut starts = 0;
        let mut closed = 0;
        let mut sequential = true;
        let mut header = false;
        let mut ordinal_col = 0;
        for row in rows {
            let Some((r, data)) = row.split_once('\t') else {
                continue;
            };
            let Ok(r) = r.parse::<usize>() else { continue };
            let owned: Vec<String> = data
                .split('\t')
                .map(|c| {
                    if escaped {
                        unescape_cell(c).trim().to_owned()
                    } else {
                        c.trim().to_owned()
                    }
                })
                .collect();
            let cells: Vec<&str> = owned.iter().map(String::as_str).collect();
            let label = cells
                .iter()
                .flat_map(|c| c.split_whitespace())
                .collect::<Vec<_>>()
                .join(" ")
                .to_lowercase();
            // Merged graph cells are propagated by excel_prepare ("1 2 3 3 3 4"):
            // collapse consecutive duplicates so the numbering row is still a header.
            let mut graphs: Vec<&str> = Vec::new();
            for c in cells.iter().copied().filter(|c| !c.is_empty()) {
                if graphs.last() != Some(&c) {
                    graphs.push(c);
                    if graphs.len() == 4 {
                        break;
                    }
                }
            }
            let numbering = graphs.starts_with(&["1", "2", "3", "4"]);
            if numbering
                || (label.contains("наименование")
                    && (label.contains("№") || label.contains("обоснование")))
            {
                header = true;
                // Repeated column numbering can move the ordinal mid-sheet.
                // A blank ordinal on a resource row must not move it back.
                if numbering {
                    ordinal_col = cells.iter().position(|v| *v == "1").unwrap_or(0);
                }
                continue;
            }
            let first = cells.get(ordinal_col).copied().unwrap_or("");
            if total.is_match(&label) {
                if let Some(mut p) = open.take() {
                    p.total = true;
                    p.end = r;
                    m.push(p, &key, sheet + 1, false);
                    closed += 1;
                } else {
                    m.uncertain = true;
                }
                continue;
            }
            let section_start = boundary.is_match(&label);
            let stop = section_start
                || ((label.starts_with("итого") || label.starts_with("всего"))
                    && !label.contains("прямые затрат"));
            let start = number.is_match(first)
                && cells
                    .iter()
                    .skip(ordinal_col + 1)
                    .any(|s| s.chars().any(char::is_alphabetic))
                && cells
                    .iter()
                    .skip(ordinal_col + 1)
                    .any(|s| s.chars().any(|c| c.is_ascii_digit()));
            if stop || start {
                if let Some(p) = open.take() {
                    m.push(p, &key, sheet + 1, false);
                }
                if section_start {
                    section = Some(r);
                }
                if start {
                    starts += 1;
                    sequential &= first.parse::<usize>() == Ok(starts);
                    open = Some(Position {
                        number: first.into(),
                        start: r,
                        end: r,
                        total: false,
                        resources: false,
                        section,
                    });
                }
            } else if let Some(p) = &mut open {
                p.end = r;
                p.resources |= !label.starts_with("итого")
                    && cells.iter().filter(|s| !s.is_empty()).count() >= 3;
            }
        }
        if let Some(p) = open {
            m.push(p, &key, sheet + 1, false);
        }
        // Exact requires corroboration: every item closed, or an uninterrupted numbered table.
        m.uncertain |= (header && starts == 0)
            || (starts > 0 && closed != starts && !(closed == 0 && header && sequential));
    }
    m.finish(text)
}

pub fn pdf(text: &str) -> Value {
    let pattern = Regex::new(r"^page:(\d+):line:(\d+)\t\s*([0-9]{1,7})[.)]?\s+(.+)$").unwrap();
    let mut m = Manifest::default();
    for line in text.lines() {
        let Some(c) = pattern.captures(line) else {
            continue;
        };
        if !c[4].chars().any(char::is_alphabetic) || !c[4].chars().any(|c| c.is_ascii_digit()) {
            continue;
        }
        let (Ok(page), Ok(row)) = (c[1].parse::<usize>(), c[2].parse::<usize>()) else {
            continue;
        };
        m.uncertain |= c[3].parse::<usize>() != Ok(m.entries.len() + 1);
        m.push(
            Position {
                number: c[3].into(),
                start: row,
                end: row,
                total: false,
                resources: false,
                section: None,
            },
            &format!("page:{page}"),
            page,
            true,
        );
    }
    m.uncertain |= m.entries.len() < 2;
    m.finish(text)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn rim_uses_spans_not_printed_numbers() {
        let m = grid(
            "## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: ЛСР\n40\t1\tМонтаж\t2\n41\t\tМатериал\t2\t3\n42\t\tВсего по позиции\t6\n43\t1\tРаботы\t3\n44\t\tИтого по позиции\t8",
        );
        assert_eq!(m["confidence"], "exact");
        assert_eq!(m["total_positions"], 2);
        assert_eq!(m["entries"][0]["total_anchor"], "sheet:1:row:42");
        assert_eq!(m["entries"][1]["position_id"], 1);
    }
    #[test]
    fn escaped_multiline_total_closes_position() {
        let m = grid(
            "## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: ЛСР\n40\t1\tМонтаж\\nстен\t2\n41\t\tВсего по\\nпозиции\t6\n42\t2\tРаботы\t3\n43\t\tИтого по позиции\t8",
        );
        assert_eq!(m["confidence"], "exact");
        assert_eq!(m["total_positions"], 2);
        assert_eq!(m["entries"][0]["total_anchor"], "sheet:1:row:41");
        assert_eq!(unescape_cell(r"a\\b\q\tc"), "a\\b\\q\tc");
    }

    #[test]
    fn merged_numbering_row_is_still_a_header() {
        let m = grid(
            "## SHEET: A\n1\t\t1\t2\t3\t3\t3\t4\n2\t\t1\tWork\tWork\tWork\tm\t2\n3\t\t2\tMore\tMore\tMore\tm\t3",
        );
        assert_eq!(m["confidence"], "exact");
        assert_eq!(m["total_positions"], 2);
    }

    #[test]
    fn ordinal_follows_repeated_headers() {
        let m = grid(
            "grid\n## SHEET: A\n1\t1\t2\t3\t4\n2\t1\tWork\t2\n3\t\t1\t2\t3\t4\n4\t\t2\tWork\t3",
        );
        assert_eq!(m["confidence"], "exact");
        assert_eq!(m["total_positions"], 2);
    }

    #[test]
    fn confidence_requires_evidence() {
        assert_eq!(pdf("")["confidence"], "unknown");
        assert_eq!(
            pdf("page:1:line:1\t1 Work 2\npage:1:line:2\t3 Work 5")["confidence"],
            "estimated"
        );
        let mut text = "grid\n## SHEET: A\n1\t1\t2\t3\t4\n".to_string();
        for n in 1..=5000 {
            text.push_str(&format!("{}\t{n}\tWork\t2\n", n + 1));
        }
        let m = grid(&text);
        assert_eq!(m["confidence"], "exact");
        assert_eq!(m["total_positions"], 5000);
    }
}
