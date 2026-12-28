-- Shared by PHP and Rust inside the source transaction. Parameters occur once, in order.
INSERT INTO ap_inbox_push (spool_id, owner_user_id, source_kind, source_id, source_created, actor_id, push_type)
VALUES ($1::bigint, $2::bigint, $3::text, $4::bigint, $5::text, $6::text, $7::text)
ON CONFLICT (owner_user_id, source_kind, source_id, source_created) DO NOTHING
