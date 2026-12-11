//! Единая классификация отказа загрузки файла в Agelto.
//!
//! Раньше Tier-1 и Tier-2 решали это по-разному: Tier-2 отправлял любой отказ как
//! повторяемый `source_unavailable`, поэтому превышение `max_bytes` (413) зря тратило
//! все попытки, а HTML/Anubis-ответ терялся из-за регистрозависимого поиска по тексту.

/// Что сообщить серверу после неудачной загрузки.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum UploadFailure {
    /// Аренда потеряна (401/409): задача уже не наша, сообщать об отказе нельзя.
    LeaseLost,
    /// Сервер не узнаёт задачу или профиль (403/404): повтор той же аренды бессмысленен.
    LeaseRejected,
    /// Файл больше потолка задачи (413): постоянный отказ.
    TooLarge,
    /// Вместо документа пришла HTML-страница или антибот-заглушка.
    HtmlPayload,
    /// Бинарный файл для текстовой задачи (CSV/XML/HTML листинга или карточки).
    UnexpectedBinary,
    /// Сеть, 5xx, обрыв или порча промежуточного файла: имеет смысл повторить.
    Transient,
}

impl UploadFailure {
    pub fn classify(status: Option<u16>, hint: &str) -> Self {
        let hint = hint.to_ascii_lowercase();
        match status {
            Some(401 | 409) => Self::LeaseLost,
            Some(403 | 404) => Self::LeaseRejected,
            Some(413) => Self::TooLarge,
            Some(422)
                if hint.contains("antibot") || hint.contains("anubis") || hint.contains("html") =>
            {
                Self::HtmlPayload
            }
            Some(422)
                if hint.contains("invalid_csv_payload") || hint.contains("binary payload") =>
            {
                Self::UnexpectedBinary
            }
            _ => Self::Transient,
        }
    }

    /// `None` — серверу ничего не отправляем.
    pub fn error_code(self) -> Option<&'static str> {
        match self {
            Self::LeaseLost => None,
            Self::LeaseRejected => Some("lease_expired"),
            Self::TooLarge => Some("max_bytes_exceeded"),
            Self::HtmlPayload => Some("anubis_blocked"),
            Self::UnexpectedBinary => Some("invalid_csv_payload"),
            Self::Transient => Some("source_unavailable"),
        }
    }

    pub fn retryable(self) -> bool {
        matches!(
            self,
            Self::HtmlPayload | Self::UnexpectedBinary | Self::Transient
        )
    }
}

#[cfg(test)]
mod tests {
    use super::UploadFailure::{self, *};

    #[test]
    fn classifies_server_and_transport_outcomes() {
        let cases: [(Option<u16>, &str, UploadFailure); 12] = [
            (Some(401), "", LeaseLost),
            (
                Some(409),
                "Download task lease is inactive or expired.",
                LeaseLost,
            ),
            (Some(403), "", LeaseRejected),
            (Some(404), "Download task not found.", LeaseRejected),
            (Some(413), "Payload exceeds max_bytes ceiling.", TooLarge),
            // Сообщение сервера для прямой загрузки начинается с заглавных букв.
            (
                Some(422),
                "HTML or Anubis challenge payload rejected.",
                HtmlPayload,
            ),
            (Some(422), "html_payload_rejected", HtmlPayload),
            (
                Some(422),
                "Binary payload rejected for text acquisition task.",
                UnexpectedBinary,
            ),
            (Some(422), "Payload SHA-256 mismatch.", Transient),
            (Some(503), "Temporary upload spool unavailable.", Transient),
            (None, "multipart_transport_failed", Transient),
            (None, "multipart_file_changed", Transient),
        ];
        for (status, hint, expected) in cases {
            assert_eq!(
                UploadFailure::classify(status, hint),
                expected,
                "{status:?} {hint}"
            );
        }
    }

    #[test]
    fn permanent_failures_are_not_retried_and_lease_loss_is_not_reported() {
        assert!(!TooLarge.retryable());
        assert!(!LeaseRejected.retryable());
        assert!(Transient.retryable());
        assert_eq!(LeaseLost.error_code(), None);
        assert_eq!(TooLarge.error_code(), Some("max_bytes_exceeded"));
        assert_eq!(HtmlPayload.error_code(), Some("anubis_blocked"));
    }
}
