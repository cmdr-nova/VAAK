//! Retry decisions for POST /api/v1/statuses. A lookup must load the current
//! owner-scoped object. A missing object never permits a second publish.
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum StatusKeyAction {
    Claim,
    Conflict,
    Busy,
    Lookup,
}

pub fn status_key_action(
    now: i64,
    created_at: i64,
    expires_at: i64,
    same_input: bool,
    completed: bool,
) -> StatusKeyAction {
    if now >= expires_at {
        StatusKeyAction::Claim
    } else if !same_input {
        StatusKeyAction::Conflict
    } else if !completed && now < created_at.saturating_add(60) {
        StatusKeyAction::Busy
    } else {
        StatusKeyAction::Lookup
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(serde::Deserialize)]
    struct Case {
        age: i64,
        same: bool,
        done: bool,
        action: StatusKeyAction,
    }

    #[test]
    fn matches_php_retry_decisions() {
        let cases: Vec<Case> =
            serde_json::from_str(include_str!("../../../api/fixtures/masto-status-keys.json"))
                .unwrap();
        for c in cases {
            assert_eq!(
                status_key_action(100 + c.age, 100, 3700, c.same, c.done),
                c.action
            );
        }
    }
}
