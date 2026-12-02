<?php

namespace App\Database\Migrations;

use App\Libraries\AuditTables;
use CodeIgniter\Database\Migration;

/**
 * Freezes a stock count's reasons once the count leaves "Reasons needed" (an audit record).
 *
 * Adds the trigger stock_count_line_reason_frozen: an UPDATE that changes stock_count_line.reason
 * is refused unless the line's count has status exactly 'Reasons needed' (StockCount::REASONS, the
 * stored value). Every path that writes reasons (Send to owner, the owner's own Apply count, and
 * auto-save) writes them while the count is still 'Reasons needed' and changes the status after.
 *
 * up() recreates only the stock_count_line triggers (stock_count_line_locked and
 * stock_count_line_no_delete are recreated unchanged); no table or row is touched. down() drops
 * only the new trigger: the old rule (reasons writable at any time) is back.
 *
 * A fresh install gets the same rule from CreateStockCount (AuditTables::createTriggers), so on a
 * fresh install this migration just recreates what is already there.
 */
class FreezeStockCountReasons extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('stock_count_line') && $this->db->tableExists('stock_count')) {
            AuditTables::createTriggers($this->db, 'stock_count_line');
        }
    }

    public function down()
    {
        AuditTables::dropTrigger($this->db, 'stock_count_line_reason_frozen');
    }
}
