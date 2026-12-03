<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Columns created with float(12, 4) are `real` on PostgreSQL and single precision FLOAT on MySQL,
 * which keep only about 7 significant digits (the 4 decimal places were never applied). Quantities
 * become exact decimals so balances add up exactly, and everything else becomes double precision.
 *
 * SQLite already stores floats as doubles, so it's left alone.
 */
return new class extends Migration
{
    /**
     * @var array<string, list<string>>
     */
    private const QUANTITY_COLUMNS = [
        'transactions' => ['quantity'],
        'holdings' => ['quantity'],
    ];

    /**
     * @var array<string, list<string>>
     */
    private const DOUBLE_COLUMNS = [
        'transactions' => ['cost_basis', 'sale_price', 'cost_basis_base', 'sale_price_base'],
        'holdings' => ['average_cost_basis', 'total_cost_basis', 'realized_gain_dollars', 'dividends_earned'],
        'market_data' => ['market_value', 'market_value_base', 'fifty_two_week_low', 'fifty_two_week_high', 'last_dividend_amount', 'dividend_yield', 'trailing_pe', 'forward_pe', 'book_value'],
        'daily_change' => ['total_market_value'],
        'dividends' => ['dividend_amount', 'dividend_amount_base'],
        'splits' => ['split_amount'],
        'currency_rates' => ['rate'],
    ];

    private const QUANTITY_PRECISION = 36;

    private const QUANTITY_SCALE = 18;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->alterPostgres(
                'numeric('.self::QUANTITY_PRECISION.', '.self::QUANTITY_SCALE.')',
                'double precision',
                // through text, which gives the shortest decimal that reads back as the same real (so 29.99 and
                // not 29.9899997711182 as a straight cast gives, or 123457 as a cast through numeric gives)
                fn (string $column, string $type) => "{$column}::text::{$type}",
            ),
            'mysql', 'mariadb' => $this->alterMySql(
                fn (Blueprint $table, string $column) => $table->decimal($column, self::QUANTITY_PRECISION, self::QUANTITY_SCALE),
                fn (Blueprint $table, string $column) => $table->double($column),
            ),
            default => null,
        };
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->alterPostgres(
                'real',
                'real',
                fn (string $column, string $type) => "{$column}::{$type}",
            ),
            'mysql', 'mariadb' => $this->alterMySql(
                fn (Blueprint $table, string $column) => $table->float($column, 12),
                fn (Blueprint $table, string $column) => $table->float($column, 12),
            ),
            default => null,
        };
    }

    /**
     * One ALTER TABLE per table, so each table is rewritten once. Nullability and defaults are kept.
     *
     * @param  Closure(string, string): string  $using
     */
    private function alterPostgres(string $quantityType, string $doubleType, Closure $using): void
    {
        // any value above zero gives the shortest exact text for a real
        DB::statement('SET extra_float_digits = 1');

        foreach ($this->columnsByTable($quantityType, $doubleType) as $table => $columns) {
            $defaults = collect(Schema::getColumns($table))->pluck('default', 'name');

            $alterations = collect($columns)
                ->map(function (string $type, string $column) use ($using, $defaults) {
                    $alteration = "ALTER COLUMN {$column} TYPE {$type} USING ".$using($column, $type);

                    // a default like '0'::real keeps its old type unless it's set again
                    if (preg_match("/^'?(-?[\d.]+)'?(::[\w ]+)?$/", (string) $defaults[$column], $default)) {
                        $alteration .= ", ALTER COLUMN {$column} SET DEFAULT {$default[1]}";
                    }

                    return $alteration;
                })
                ->implode(', ');

            DB::statement('ALTER TABLE '.DB::getTablePrefix()."{$table} {$alterations}");
        }
    }

    /**
     * Changing a column on MySQL drops what isn't restated, so nullability and defaults are read back first.
     *
     * @param  Closure(Blueprint, string): mixed  $quantityColumn
     * @param  Closure(Blueprint, string): mixed  $doubleColumn
     */
    private function alterMySql(Closure $quantityColumn, Closure $doubleColumn): void
    {
        foreach ($this->columnsByTable('quantity', 'double') as $table => $columns) {
            $existing = collect(Schema::getColumns($table))->keyBy('name');

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $existing, $quantityColumn, $doubleColumn) {
                foreach ($columns as $column => $kind) {
                    $definition = $kind === 'quantity'
                        ? $quantityColumn($blueprint, $column)
                        : $doubleColumn($blueprint, $column);

                    $definition->nullable($existing[$column]['nullable']);

                    if (! is_null($existing[$column]['default'])) {
                        $definition->default(trim($existing[$column]['default'], "'"));
                    }

                    $definition->change();
                }
            });
        }
    }

    /**
     * @return array<string, array<string, string>> the type of each column, by table
     */
    private function columnsByTable(string $quantityType, string $doubleType): array
    {
        $columnsByTable = [];

        foreach (self::QUANTITY_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $columnsByTable[$table][$column] = $quantityType;
            }
        }

        foreach (self::DOUBLE_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $columnsByTable[$table][$column] = $doubleType;
            }
        }

        return $columnsByTable;
    }
};
