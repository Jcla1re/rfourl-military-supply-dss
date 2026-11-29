<?php

namespace App\Models;

use CodeIgniter\Model;

class SalesItemModel extends Model
{
    protected $table            = 'sales_item';
    protected $primaryKey       = 'sales_item_id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    protected $allowedFields = [
        'sales_id',
        'item_id',
        'quantity_sold',
        'selling_price',
        'unit_cost',     // cost at the time of sale (PosCheckout); NULL = sold before costs were recorded
        'is_bulk',
    ];

    protected $useTimestamps = false;

    public function forSale(int $salesId): array
    {
        return $this->select('sales_item.*, products.item_name')
            ->join('products', 'products.item_id = sales_item.item_id', 'left')
            ->where('sales_id', $salesId)
            ->findAll();
    }

    /** Lines of real sales only: joins the receipt and leaves voided sales out. */
    private function realSales()
    {
        return $this->join('sales_transaction', 'sales_transaction.sales_id = sales_item.sales_id')
            ->where(SalesTransactionModel::notVoided(), null, false);
    }

    public function topSellers(int $limit = 5, ?int $year = null): array
    {
        $builder = $this->select('sales_item.item_id, products.item_name, SUM(sales_item.quantity_sold) as units_sold')
            ->join('products', 'products.item_id = sales_item.item_id', 'left');
        $this->realSales();

        if ($year !== null) {
            $builder->where('YEAR(sales_transaction.sale_date)', $year);
        }

        return $builder->groupBy('sales_item.item_id')
            ->orderBy('units_sold', 'DESC')
            ->findAll($limit);
    }

    /**
     * Revenue per item (quantity_sold * selling_price), ranked highest
     * first. Feeds the ABC (Pareto) classification panel — optionally
     * scoped to a single year to match the Trend Analysis page filter.
     */
    public function revenueByItem(?int $year = null): array
    {
        $builder = $this->select('sales_item.item_id, products.item_name, products.size, products.product_code, SUM(sales_item.quantity_sold * sales_item.selling_price) as revenue')
            ->join('products', 'products.item_id = sales_item.item_id', 'left');
        $this->realSales();

        if ($year !== null) {
            $builder->where('YEAR(sales_transaction.sale_date)', $year);
        }

        return $builder->groupBy('sales_item.item_id')
            ->orderBy('revenue', 'DESC')
            ->findAll();
    }

    /**
     * Units sold per calendar day between two dates (inclusive), optionally
     * scoped to one item. Feeds the Trend Analysis weekly chart's daily
     * series (and its "last week" comparison).
     */
    public function dailyQuantities(string $startDate, string $endDate, ?string $itemId = null): array
    {
        $builder = $this->select("DATE(sales_transaction.sale_date) as d, SUM(sales_item.quantity_sold) as qty");
        $this->realSales()
            ->where('DATE(sales_transaction.sale_date) >=', $startDate)
            ->where('DATE(sales_transaction.sale_date) <=', $endDate)
            ->groupBy('d');

        if ($itemId) {
            $builder->where('sales_item.item_id', $itemId);
        }

        return $builder->get()->getResultArray();
    }

    /**
     * Latest sale date within a given year (optionally for one item), used
     * as the "as of" anchor for the weekly chart instead of the server's
     * real-world date — this data is historical/seeded, so "today" often
     * has no relationship to whichever year is selected.
     */
    public function maxSaleDateInYear(int $year, ?string $itemId = null): ?string
    {
        $builder = $this->select('MAX(sales_transaction.sale_date) as mx');
        $this->realSales()
            ->where('YEAR(sales_transaction.sale_date)', $year);

        if ($itemId) {
            $builder->where('sales_item.item_id', $itemId);
        }

        $row = $builder->get()->getRowArray();
        return $row['mx'] ?? null;
    }

    /**
     * Units sold per item per day between two dates (inclusive), voided sales left out:
     * [item_id => [Y-m-d => qty]]. The demand the DSS run (dss:run) computes ROP / EOQ and the
     * K-Means features from.
     *
     * @return array<string, array<string, int>>
     */
    public function dailyQuantitiesByItem(string $startDate, string $endDate): array
    {
        $rows = $this->db->table('sales_item si')
            ->select('si.item_id, DATE(st.sale_date) AS d, SUM(si.quantity_sold) AS qty')
            ->join('sales_transaction st', 'st.sales_id = si.sales_id')
            ->where(SalesTransactionModel::notVoided('st'), null, false)
            ->where('DATE(st.sale_date) >=', $startDate)
            ->where('DATE(st.sale_date) <=', $endDate)
            ->groupBy('si.item_id, d')
            ->get()->getResultArray();

        $byItem = [];
        foreach ($rows as $r) {
            $byItem[$r['item_id']][$r['d']] = (int) $r['qty'];
        }

        return $byItem;
    }
}
