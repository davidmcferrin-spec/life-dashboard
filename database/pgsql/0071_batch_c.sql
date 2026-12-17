-- A pending bank charge stays after the posted charge arrives.
-- replaced_by_id points at the posted row. dropped_at marks a pending
-- row the bank removed and did not post. The row is kept either way.
-- A bill cycle can name the transaction that paid it. The link does not move money.

ALTER TABLE money_transactions
    ADD COLUMN pending SMALLINT NOT NULL DEFAULT 0 CHECK (pending IN (0, 1)),
    ADD COLUMN plaid_pending_transaction_id VARCHAR(80),
    ADD COLUMN replaced_by_id BIGINT REFERENCES money_transactions(id) ON DELETE SET NULL,
    ADD COLUMN replaced_at TIMESTAMP(0),
    ADD COLUMN dropped_at TIMESTAMP(0);

ALTER TABLE money_transactions
    ADD CONSTRAINT money_tx_not_self_replaced CHECK (replaced_by_id IS DISTINCT FROM id);

CREATE INDEX idx_money_tx_open
    ON money_transactions (user_id, posted_on DESC)
    WHERE replaced_by_id IS NULL AND dropped_at IS NULL;

CREATE INDEX idx_money_tx_replaced_by
    ON money_transactions (replaced_by_id)
    WHERE replaced_by_id IS NOT NULL;

ALTER TABLE money_bill_cycles
    ADD COLUMN transaction_id BIGINT REFERENCES money_transactions(id) ON DELETE SET NULL;

CREATE INDEX idx_money_bill_cycles_txn
    ON money_bill_cycles (transaction_id)
    WHERE transaction_id IS NOT NULL;
