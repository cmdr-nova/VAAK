//! Checkpoint contract shared with api/ap-bsky-delivery.php.
//! A worker must durably advance to an odd step before sending a create.
//! Only a confirmed receipt can advance to the following even step.
use serde::Deserialize;

#[derive(Debug, Deserialize)]
pub struct DeliveryCheckpoint {
    pub step: i32,
    pub segment_count: i32,
    pub receipts: Vec<Receipt>,
}

#[derive(Debug, Deserialize)]
pub struct Receipt {
    pub uri: String,
    pub cid: String,
}

#[derive(Debug, PartialEq, Eq)]
pub enum DeliveryAction {
    Create(usize),
    Reconcile(usize),
    Finish,
    Invalid,
}

impl DeliveryCheckpoint {
    pub fn next_action(&self) -> DeliveryAction {
        let i = self.receipts.len();
        if !(1..=42).contains(&self.segment_count)
            || !(0..=2 * self.segment_count).contains(&self.step)
            || (self.step / 2) as usize != i
        {
            return DeliveryAction::Invalid;
        }
        if i == self.segment_count as usize {
            DeliveryAction::Finish
        } else if self.step % 2 == 1 {
            DeliveryAction::Reconcile(i)
        } else {
            DeliveryAction::Create(i)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(Deserialize)]
    struct Case {
        step: i32,
        count: i32,
        confirmed: usize,
        action: String,
    }

    #[test]
    fn shared_checkpoint_decisions() {
        let cases: Vec<Case> =
            serde_json::from_str(include_str!("../../../api/fixtures/bsky-delivery.json")).unwrap();
        for c in cases {
            let checkpoint = DeliveryCheckpoint {
                step: c.step,
                segment_count: c.count,
                receipts: (0..c.confirmed)
                    .map(|i| Receipt {
                        uri: format!("at://did:plc:test/app.bsky.feed.post/{i}"),
                        cid: format!("cid-{i}"),
                    })
                    .collect(),
            };
            let expected = match c.action.as_str() {
                "create" => DeliveryAction::Create(c.confirmed),
                "reconcile" => DeliveryAction::Reconcile(c.confirmed),
                "finish" => DeliveryAction::Finish,
                "invalid" => DeliveryAction::Invalid,
                other => panic!("unexpected action {other}"),
            };
            assert_eq!(checkpoint.next_action(), expected);
        }
    }
}
