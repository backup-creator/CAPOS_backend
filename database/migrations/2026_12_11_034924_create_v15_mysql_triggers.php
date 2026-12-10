<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $this->dropTriggers();

        DB::unprepared("
            CREATE TRIGGER stores_store_uuid_before_update
            BEFORE UPDATE ON stores
            FOR EACH ROW
            BEGIN
                IF NOT (OLD.store_uuid <=> NEW.store_uuid) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'store_uuid is immutable';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER stores_before_delete
            BEFORE DELETE ON stores
            FOR EACH ROW
            BEGIN
                IF EXISTS (SELECT 1 FROM shifts WHERE store_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM sales WHERE store_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM drawer_movements WHERE store_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM sale_refunds WHERE store_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM points_customers WHERE store_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM points_loyalty_transactions WHERE store_id = OLD.id)
                   OR EXISTS (SELECT 1 FROM pos_cart_void_logs WHERE store_id = OLD.id)
                THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'store has existing ledger rows';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER shifts_closed_before_update
            BEFORE UPDATE ON shifts
            FOR EACH ROW
            BEGIN
                IF OLD.is_v15_immutable = 1
                   AND LOWER(OLD.status) = 'closed'
                THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'closed immutable shift cannot be updated';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER shifts_closed_before_delete
            BEFORE DELETE ON shifts
            FOR EACH ROW
            BEGIN
                IF OLD.is_v15_immutable = 1
                   AND LOWER(OLD.status) = 'closed'
                THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'closed immutable shift cannot be deleted';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER drawer_movements_append_only_update
            BEFORE UPDATE ON drawer_movements
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'drawer_movements is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER drawer_movements_append_only_delete
            BEFORE DELETE ON drawer_movements
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'drawer_movements is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER drawer_movements_before_insert
            BEFORE INSERT ON drawer_movements
            FOR EACH ROW
            BEGIN
                IF NEW.movement_type = 'OPENING_FLOAT'
                   AND EXISTS (
                       SELECT 1 FROM drawer_movements
                       WHERE shift_id = NEW.shift_id
                         AND movement_type = 'OPENING_FLOAT'
                   )
                THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'opening float already exists for shift';
                END IF;

                IF EXISTS (
                    SELECT 1 FROM shifts
                    WHERE uuid = NEW.shift_id
                      AND LOWER(status) = 'closed'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cannot add drawer movement to closed shift';
                END IF;

                IF NEW.movement_type = 'OPENING_FLOAT' AND NEW.amount_centavos < 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'opening float must be positive or zero';
                END IF;
                IF NEW.movement_type IN ('SALE_CASH_IN','PETTY_CASH_IN') AND NEW.amount_centavos <= 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cash-in movement must be positive';
                END IF;
                IF NEW.movement_type IN ('VOID_CASH_OUT','REFUND_CASH_OUT','PETTY_CASH_OUT') AND NEW.amount_centavos >= 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cash-out movement must be negative';
                END IF;
                IF NEW.movement_type NOT IN (
                    'OPENING_FLOAT','SALE_CASH_IN','VOID_CASH_OUT',
                    'REFUND_CASH_OUT','PETTY_CASH_IN','PETTY_CASH_OUT'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid drawer movement type';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER sale_refunds_append_only_update
            BEFORE UPDATE ON sale_refunds
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sale_refunds is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER sale_refunds_append_only_delete
            BEFORE DELETE ON sale_refunds
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sale_refunds is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER sale_refunds_before_insert
            BEFORE INSERT ON sale_refunds
            FOR EACH ROW
            BEGIN
                IF NEW.total_refund_centavos <= 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund amount must be positive';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM shifts
                    WHERE uuid = NEW.refund_shift_id
                      AND LOWER(status) = 'closed'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund must use an open shift';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER sale_refund_items_append_only_update
            BEFORE UPDATE ON sale_refund_items
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sale_refund_items is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER sale_refund_items_append_only_delete
            BEFORE DELETE ON sale_refund_items
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sale_refund_items is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER sale_refund_items_before_insert
            BEFORE INSERT ON sale_refund_items
            FOR EACH ROW
            BEGIN
                IF NEW.quantity <= 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund quantity must be positive';
                END IF;
                IF NEW.refund_amount_centavos <= 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund line amount must be positive';
                END IF;
                IF NEW.stock_disposition NOT IN ('RESTOCK','DAMAGED') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid stock disposition';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER refund_settlements_before_update
            BEFORE UPDATE ON refund_settlements
            FOR EACH ROW
            BEGIN
                IF NOT (
                    OLD.settlement_state = 'PENDING'
                    AND NEW.settlement_state = 'CONFIRMED'
                    AND OLD.refund_id = NEW.refund_id
                    AND OLD.refund_method = NEW.refund_method
                    AND OLD.amount_centavos = NEW.amount_centavos
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid refund settlement transition';
                END IF;
            END
        ");

        DB::unprepared("
            CREATE TRIGGER refund_settlements_before_delete
            BEFORE DELETE ON refund_settlements
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund settlements cannot be deleted';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER points_loyalty_append_only_update
            BEFORE UPDATE ON points_loyalty_transactions
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'points loyalty transactions is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER points_loyalty_append_only_delete
            BEFORE DELETE ON points_loyalty_transactions
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'points loyalty transactions is append-only';
            END
        ");

        DB::unprepared("
            CREATE TRIGGER points_loyalty_before_insert
            BEFORE INSERT ON points_loyalty_transactions
            FOR EACH ROW
            BEGIN
                IF NEW.points_delta = 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'points_delta cannot be zero';
                END IF;
                IF NEW.transaction_type NOT IN (
                    'EARN','REDEEM','VOID_REVERSAL','REFUND_CLAWBACK','MANUAL_ADJUST'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid points transaction type';
                END IF;
            END
        ");
    }

    public function down(): void
    {
        $this->dropTriggers();
    }

    private function dropTriggers(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $triggers = [
            'stores_store_uuid_before_update',
            'stores_before_delete',
            'shifts_closed_before_update',
            'shifts_closed_before_delete',
            'drawer_movements_append_only_update',
            'drawer_movements_append_only_delete',
            'drawer_movements_before_insert',
            'sale_refunds_append_only_update',
            'sale_refunds_append_only_delete',
            'sale_refunds_before_insert',
            'sale_refund_items_append_only_update',
            'sale_refund_items_append_only_delete',
            'sale_refund_items_before_insert',
            'refund_settlements_before_update',
            'refund_settlements_before_delete',
            'points_loyalty_append_only_update',
            'points_loyalty_append_only_delete',
            'points_loyalty_before_insert',
        ];

        foreach ($triggers as $trigger) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }
};
