use anyhow::{Context, Result, bail};
use serde_json::{Value, json};
use std::fs::File;
use std::io::Read;
use std::path::Path;

const MAX_HTML_BYTES: u64 = 8 * 1024 * 1024;

#[derive(Debug)]
enum DomNode {
    Element {
        tag: String,
        classes: Vec<String>,
        children: Vec<usize>,
    },
    Text(String),
}

pub fn parse_card_file(path: &Path) -> Result<Value> {
    if !path.is_file() {
        bail!("Укажите локальный HTML-файл карточки.");
    }
    let file =
        File::open(path).with_context(|| format!("Не удалось открыть {}", path.display()))?;
    let mut raw = Vec::new();
    file.take(MAX_HTML_BYTES + 1).read_to_end(&mut raw)?;
    parse_card_bytes(&raw)
}

pub fn parse_card_bytes(raw: &[u8]) -> Result<Value> {
    if raw.is_empty() || (raw.len() as u64) > MAX_HTML_BYTES {
        bail!("Нужен непустой HTML-файл размером до 8 МиБ.");
    }

    let decoded_storage: String;
    let html = match std::str::from_utf8(raw) {
        Ok(s) => s,
        Err(_) => {
            let (cow, _, _) = encoding_rs::WINDOWS_1251.decode(raw);
            decoded_storage = cow.into_owned();
            &decoded_storage
        }
    };
    let html = html.strip_prefix('\u{FEFF}').unwrap_or(html);

    let nodes = parse_html(html);

    let purchase_links: Vec<usize> = nodes
        .iter()
        .enumerate()
        .filter_map(|(id, node)| match node {
            DomNode::Element { classes, .. }
                if classes.iter().any(|c| c == "cardMainInfo__purchaseLink") =>
            {
                Some(id)
            }
            _ => None,
        })
        .collect();

    if purchase_links.len() != 1 {
        bail!("В сохранённой странице отсутствует однозначный номер закупки.");
    }

    let raw_number = extract_visible_text(&nodes, purchase_links[0]);
    let reg_number = extract_reg_number(&raw_number).ok_or_else(|| {
        anyhow::anyhow!("В сохранённой странице отсутствует однозначный номер закупки.")
    })?;

    let mut fields = Vec::new();
    for node in &nodes {
        let DomNode::Element {
            tag,
            classes,
            children,
        } = node
        else {
            continue;
        };
        if tag != "section" || !classes.iter().any(|c| c == "blockInfo__section") {
            continue;
        }
        let mut label = String::new();
        let mut value = String::new();
        for &child_id in children {
            let DomNode::Element {
                classes: child_classes,
                ..
            } = &nodes[child_id]
            else {
                continue;
            };
            if label.is_empty() && child_classes.iter().any(|c| c == "section__title") {
                label = extract_visible_text(&nodes, child_id).trim().to_string();
            } else if value.is_empty() && child_classes.iter().any(|c| c == "section__info") {
                value = extract_visible_text(&nodes, child_id).trim().to_string();
            }
        }
        if !label.is_empty() && !value.is_empty() {
            fields.push(json!({ "label": label, "value": value }));
        }
    }

    Ok(json!({
        "schema": "eis.common_info_fields.v1",
        "regNumber": reg_number,
        "fields": fields,
    }))
}

fn extract_reg_number(text: &str) -> Option<String> {
    let trimmed = text.trim();
    let without_sign = trimmed.strip_prefix('№').unwrap_or(trimmed).trim();
    if without_sign.len() == 19 && without_sign.bytes().all(|b| b.is_ascii_digit()) {
        Some(without_sign.to_string())
    } else {
        None
    }
}

fn extract_visible_text(nodes: &[DomNode], id: usize) -> String {
    let mut out = String::new();
    collect_visible_text(nodes, id, &mut out);
    out
}

fn collect_visible_text(nodes: &[DomNode], id: usize, out: &mut String) {
    match &nodes[id] {
        DomNode::Text(t) => out.push_str(t),
        DomNode::Element { tag, children, .. } => {
            if matches!(tag.as_str(), "script" | "style" | "noscript") {
                return;
            }
            for &child in children {
                collect_visible_text(nodes, child, out);
            }
        }
    }
}

fn parse_html(input: &str) -> Vec<DomNode> {
    let mut nodes = vec![DomNode::Element {
        tag: "__root__".to_string(),
        classes: Vec::new(),
        children: Vec::new(),
    }];
    let mut stack = vec![0usize];
    let bytes = input.as_bytes();
    let mut i = 0usize;

    while i < bytes.len() {
        if bytes[i] != b'<' {
            let start = i;
            while i < bytes.len() && bytes[i] != b'<' {
                i += 1;
            }
            let text = decode_entities(&input[start..i]);
            if !text.is_empty() {
                let text_id = nodes.len();
                nodes.push(DomNode::Text(text));
                append_child(&mut nodes, *stack.last().unwrap_or(&0), text_id);
            }
            continue;
        }

        // Comment <!-- ... -->
        if bytes[i..].starts_with(b"<!--") {
            if let Some(rel) = find_subsequence(&bytes[i + 4..], b"-->") {
                i = i + 4 + rel + 3;
            } else {
                break;
            }
            continue;
        }

        // DOCTYPE, CDATA, processing instruction <!...> or <?...>
        if bytes.get(i + 1).is_some_and(|b| *b == b'!' || *b == b'?') {
            if let Some(rel) = bytes[i + 2..].iter().position(|&b| b == b'>') {
                i = i + 2 + rel + 1;
            } else {
                break;
            }
            continue;
        }

        // Closing tag </tag>
        if bytes.get(i + 1) == Some(&b'/') {
            let name_start = i + 2;
            let mut j = name_start;
            while j < bytes.len() && bytes[j] != b'>' && !bytes[j].is_ascii_whitespace() {
                j += 1;
            }
            let close_tag = input[name_start..j].to_ascii_lowercase();
            while j < bytes.len() && bytes[j] != b'>' {
                j += 1;
            }
            if j < bytes.len() {
                j += 1;
            }
            i = j;
            if let Some(pos) = stack.iter().rposition(|&nid| match &nodes[nid] {
                DomNode::Element { tag, .. } => *tag == close_tag && nid != 0,
                _ => false,
            }) {
                stack.truncate(pos);
            }
            continue;
        }

        // Opening tag <tag ...>
        let mut name_end = i + 1;
        while name_end < bytes.len()
            && !bytes[name_end].is_ascii_whitespace()
            && bytes[name_end] != b'>'
            && bytes[name_end] != b'/'
        {
            name_end += 1;
        }
        if name_end == i + 1 {
            // Stray literal '<'
            let text_id = nodes.len();
            nodes.push(DomNode::Text("<".to_string()));
            append_child(&mut nodes, *stack.last().unwrap_or(&0), text_id);
            i += 1;
            continue;
        }
        let tag = input[i + 1..name_end].to_ascii_lowercase();
        let (attrs_end, tag_end, self_closing) = scan_start_tag(bytes, name_end);
        let classes = extract_class_list(&input[name_end..attrs_end]);
        i = tag_end;

        if matches!(tag.as_str(), "script" | "style" | "noscript") {
            let elem_id = nodes.len();
            nodes.push(DomNode::Element {
                tag: tag.clone(),
                classes,
                children: Vec::new(),
            });
            append_child(&mut nodes, *stack.last().unwrap_or(&0), elem_id);
            if !self_closing {
                let end_marker = format!("</{tag}");
                if let Some(end_pos) = find_end_raw_tag(&bytes[i..], end_marker.as_bytes()) {
                    i += end_pos;
                } else {
                    break;
                }
            }
            continue;
        }

        let elem_id = nodes.len();
        nodes.push(DomNode::Element {
            tag: tag.clone(),
            classes,
            children: Vec::new(),
        });
        append_child(&mut nodes, *stack.last().unwrap_or(&0), elem_id);

        if !self_closing && !is_void_tag(&tag) {
            stack.push(elem_id);
        }
    }

    nodes
}

fn append_child(nodes: &mut [DomNode], parent: usize, child: usize) {
    if let Some(DomNode::Element { children, .. }) = nodes.get_mut(parent) {
        children.push(child);
    }
}

fn is_void_tag(tag: &str) -> bool {
    matches!(
        tag,
        "area"
            | "base"
            | "br"
            | "col"
            | "embed"
            | "hr"
            | "img"
            | "input"
            | "link"
            | "meta"
            | "param"
            | "source"
            | "track"
            | "wbr"
    )
}

fn scan_start_tag(bytes: &[u8], mut i: usize) -> (usize, usize, bool) {
    let mut quote: Option<u8> = None;
    let mut last_non_ws: Option<usize> = None;
    while i < bytes.len() {
        let b = bytes[i];
        if let Some(q) = quote {
            if b == q {
                quote = None;
                last_non_ws = Some(i);
            }
            i += 1;
            continue;
        }
        match b {
            b'"' | b'\'' => {
                quote = Some(b);
                last_non_ws = Some(i);
                i += 1;
            }
            b'>' => {
                let self_closing = last_non_ws.is_some_and(|idx| bytes[idx] == b'/');
                let attrs_end = if self_closing {
                    last_non_ws.unwrap_or(i)
                } else {
                    i
                };
                return (attrs_end, i + 1, self_closing);
            }
            _ => {
                if !b.is_ascii_whitespace() {
                    last_non_ws = Some(i);
                }
                i += 1;
            }
        }
    }
    (bytes.len(), bytes.len(), false)
}

fn extract_class_list(attrs: &str) -> Vec<String> {
    let bytes = attrs.as_bytes();
    let mut i = 0usize;
    while i < bytes.len() {
        while i < bytes.len() && bytes[i].is_ascii_whitespace() {
            i += 1;
        }
        let name_start = i;
        while i < bytes.len()
            && !bytes[i].is_ascii_whitespace()
            && bytes[i] != b'='
            && bytes[i] != b'/'
        {
            i += 1;
        }
        if name_start == i {
            i += 1;
            continue;
        }
        let attr_name = &attrs[name_start..i];
        while i < bytes.len() && bytes[i].is_ascii_whitespace() {
            i += 1;
        }
        let mut attr_val = "";
        if i < bytes.len() && bytes[i] == b'=' {
            i += 1;
            while i < bytes.len() && bytes[i].is_ascii_whitespace() {
                i += 1;
            }
            if i < bytes.len() && (bytes[i] == b'"' || bytes[i] == b'\'') {
                let q = bytes[i];
                i += 1;
                let vstart = i;
                while i < bytes.len() && bytes[i] != q {
                    i += 1;
                }
                attr_val = &attrs[vstart..i];
                if i < bytes.len() {
                    i += 1;
                }
            } else {
                let vstart = i;
                while i < bytes.len() && !bytes[i].is_ascii_whitespace() {
                    i += 1;
                }
                attr_val = &attrs[vstart..i];
            }
        }
        if attr_name.eq_ignore_ascii_case("class") {
            return decode_entities(attr_val)
                .split_whitespace()
                .map(str::to_string)
                .collect();
        }
    }
    Vec::new()
}

fn find_subsequence(haystack: &[u8], needle: &[u8]) -> Option<usize> {
    haystack.windows(needle.len()).position(|w| w == needle)
}

fn find_end_raw_tag(haystack: &[u8], prefix_lower: &[u8]) -> Option<usize> {
    let len = prefix_lower.len();
    if haystack.len() < len {
        return None;
    }
    let mut i = 0;
    while i + len <= haystack.len() {
        if haystack[i..i + len]
            .iter()
            .zip(prefix_lower)
            .all(|(a, b)| a.to_ascii_lowercase() == *b)
        {
            let mut j = i + len;
            if j < haystack.len() && (haystack[j] == b'>' || haystack[j].is_ascii_whitespace()) {
                while j < haystack.len() && haystack[j] != b'>' {
                    j += 1;
                }
                if j < haystack.len() {
                    return Some(j + 1);
                }
            }
        }
        i += 1;
    }
    None
}

fn decode_entities(input: &str) -> String {
    if !input.contains('&') {
        return input.to_string();
    }
    let mut out = String::with_capacity(input.len());
    let mut rest = input;
    while let Some(amp) = rest.find('&') {
        out.push_str(&rest[..amp]);
        let after = &rest[amp + 1..];
        if let Some(semi) = after.find(';').filter(|&idx| idx > 0 && idx <= 16) {
            let entity = &after[..semi];
            if let Some(ch) = decode_one_entity(entity) {
                out.push(ch);
                rest = &after[semi + 1..];
                continue;
            }
        }
        out.push('&');
        rest = after;
    }
    out.push_str(rest);
    out
}

fn decode_one_entity(entity: &str) -> Option<char> {
    match entity {
        "amp" => Some('&'),
        "lt" => Some('<'),
        "gt" => Some('>'),
        "quot" => Some('"'),
        "apos" => Some('\''),
        "nbsp" => Some('\u{00A0}'),
        "laquo" => Some('«'),
        "raquo" => Some('»'),
        "ndash" => Some('–'),
        "mdash" => Some('—'),
        _ if entity.starts_with("#x") || entity.starts_with("#X") => {
            u32::from_str_radix(&entity[2..], 16)
                .ok()
                .and_then(char::from_u32)
        }
        _ if entity.starts_with('#') => entity[1..].parse::<u32>().ok().and_then(char::from_u32),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_utf8_eis_card_and_ignores_scripts_and_nested_sections() {
        let html = r#"<!DOCTYPE html>
<html><body>
<div class="cardMainInfo__header">
  <a class="extra cardMainInfo__purchaseLink" href="\#">&#8470;&nbsp;0338200009125000001<script>9999999999999999999</script></a>
</div>
<section class="blockInfo__section">
  <div class="nested"><span class="section__title">Ignored</span><span class="section__info">Ignored</span></div>
  <span class="section__title">  Идентификационный код закупки (ИКЗ) </span>
  <span class="section__info"><span>252410001365041010100100020011811244</span><style>.x{}</style></span>
</section>
<section class="blockInfo__section">
  <span class="section__title">Наименование &laquo;объекта&raquo;</span>
  <span class="section__info">Поставка &amp; монтаж</span>
</section>
</body></html>"#.as_bytes();

        let card = parse_card_bytes(html).unwrap();
        assert_eq!(card["schema"], "eis.common_info_fields.v1");
        assert_eq!(card["regNumber"], "0338200009125000001");
        assert_eq!(
            card["fields"],
            json!([
                {"label": "Идентификационный код закупки (ИКЗ)", "value": "252410001365041010100100020011811244"},
                {"label": "Наименование «объекта»", "value": "Поставка & монтаж"}
            ])
        );
    }

    #[test]
    fn parses_windows_1251_card_into_utf8() {
        let utf8_html = r#"<html><body>
<a class="cardMainInfo__purchaseLink">№ 0338200009125000002</a>
<section class="blockInfo__section">
  <span class="section__title">Идентификационный код закупки (ИКЗ)</span>
  <span class="section__info">252410001365041010100100020011811244</span>
</section>
<section class="blockInfo__section">
  <span class="section__title">Способ определения поставщика</span>
  <span class="section__info">Электронный аукцион</span>
</section>
</body></html>"#;
        let (encoded, _, had_errors) = encoding_rs::WINDOWS_1251.encode(utf8_html);
        assert!(!had_errors);

        let card = parse_card_bytes(&encoded).unwrap();
        assert_eq!(card["regNumber"], "0338200009125000002");
        assert_eq!(card["fields"][1]["title"], Value::Null);
        assert_eq!(
            card["fields"][1],
            json!({"label": "Способ определения поставщика", "value": "Электронный аукцион"})
        );
    }

    #[test]
    fn rejects_missing_or_duplicate_purchase_link() {
        assert!(parse_card_bytes(b"<html><body>empty</body></html>").is_err());
        assert!(
            parse_card_bytes(
                br#"<a class="cardMainInfo__purchaseLink">0338200009125000001</a>
                    <a class="cardMainInfo__purchaseLink">0338200009125000001</a>"#
            )
            .is_err()
        );
    }
}
