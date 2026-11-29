<?php

declare(strict_types=1);

namespace JardisSupport\DbQuery\Tests\Unit\Query;

use JardisSupport\Contract\DbQuery\DbPreparedQueryInterface;
use JardisSupport\DbQuery\DbInsert;
use JardisSupport\DbQuery\DbQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bindings of a SELECT stand in the order of the placeholders in its SQL - however the calls were ordered.
 *
 * Class: "the binding list follows the call order of the conditions, the SQL follows the clause order".
 * Invariant: `bindings()` = all WHERE bindings (WHERE subqueries and EXISTS at their place), then all
 * HAVING bindings - independent of whether having() is called before or between where() calls,
 * recursively in every subquery.
 *
 * Every condition carries a value of its own (W* = WHERE, H* = HAVING), so a swapped binding cannot pass.
 */
class BindingOrderTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function dialects(): array
    {
        return [
            'mysql' => ['mysql'],
            'mariadb' => ['mariadb'],
            'postgres' => ['postgres'],
            'sqlite' => ['sqlite'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function jsonContainsDialects(): array
    {
        return ['mysql' => ['mysql'], 'mariadb' => ['mariadb'], 'postgres' => ['postgres']];
    }

    /** Backtick-quoted expectation -> the dialect's identifier quoting */
    private function q(string $dialect, string $sql): string
    {
        return $dialect === 'postgres' ? str_replace('`', '"', $sql) : $sql;
    }

    private function sub(string $table, string $value): DbQuery
    {
        return (new DbQuery())->select('id')->from($table)->where('x')->equals($value);
    }

    /**
     * @param list<mixed> $bindings
     */
    private function assertPrepared(string $dialect, DbQuery $query, string $sql, array $bindings): void
    {
        $result = $query->sql($dialect, true);
        $this->assertInstanceOf(DbPreparedQueryInterface::class, $result);
        $this->assertSame($this->q($dialect, $sql), $result->sql());
        $this->assertSame($bindings, $result->bindings());
    }

    #[DataProvider('dialects')]
    public function testHavingBeforeWhere(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, COUNT(*) c')->from('t')
            ->groupBy('cat')
            ->having('COUNT(*)')->greater(5)
            ->where('status')->equals('active');

        $this->assertPrepared(
            $dialect,
            $query,
            'SELECT `cat`, COUNT(*) c FROM `t` WHERE `status` = ? GROUP BY `cat` HAVING COUNT(*) > ?',
            ['active', 5]
        );
        $this->assertSame(
            $this->q($dialect, "SELECT `cat`, COUNT(*) c FROM `t` WHERE `status` = 'active' "
                . 'GROUP BY `cat` HAVING COUNT(*) > 5'),
            $query->sql($dialect, false)
        );
    }

    #[DataProvider('dialects')]
    public function testCaseBSubqueryInHavingBeforeWhereValue(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, MAX(id) m')->from('t')
            ->groupBy('cat')
            ->having('MAX(id)')->in($this->sub('h', 'H-SUB'))
            ->where('status')->equals('W-ACTIVE');

        $this->assertPrepared(
            $dialect,
            $query,
            'SELECT `cat`, MAX(id) m FROM `t` WHERE `status` = ? GROUP BY `cat` '
            . 'HAVING MAX(id) IN (SELECT `id` FROM `h` WHERE `x` = ?)',
            ['W-ACTIVE', 'H-SUB']
        );
    }

    #[DataProvider('dialects')]
    public function testCaseCSubqueryInWhereAfterHaving(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, COUNT(*) c')->from('t')
            ->groupBy('cat')
            ->having('COUNT(*)')->greater('H1')
            ->where('id')->in($this->sub('w', 'W-SUB'));

        $this->assertPrepared(
            $dialect,
            $query,
            'SELECT `cat`, COUNT(*) c FROM `t` WHERE `id` IN (SELECT `id` FROM `w` WHERE `x` = ?) '
            . 'GROUP BY `cat` HAVING COUNT(*) > ?',
            ['W-SUB', 'H1']
        );
    }

    #[DataProvider('dialects')]
    public function testCaseD2SecondWhereAfterHaving(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, COUNT(*) c')->from('t')
            ->where('a')->equals('W1')
            ->groupBy('cat')
            ->having('COUNT(*)')->greater('H1')
            ->where('b')->equals('W2');

        $this->assertPrepared(
            $dialect,
            $query,
            'SELECT `cat`, COUNT(*) c FROM `t` WHERE `a` = ? AND `b` = ? GROUP BY `cat` HAVING COUNT(*) > ?',
            ['W1', 'W2', 'H1']
        );
    }

    #[DataProvider('dialects')]
    public function testCaseEExistsAfterHavingAndWhere(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, COUNT(*) c')->from('t')
            ->groupBy('cat')
            ->having('COUNT(*)')->greater('H1')
            ->where('a')->equals('W1')
            ->exists($this->sub('e', 'E-SUB'));

        $this->assertPrepared(
            $dialect,
            $query,
            'SELECT `cat`, COUNT(*) c FROM `t` WHERE `a` = ? AND EXISTS (SELECT `id` FROM `e` WHERE `x` = ?) '
            . 'GROUP BY `cat` HAVING COUNT(*) > ?',
            ['W1', 'E-SUB', 'H1']
        );
    }

    #[DataProvider('jsonContainsDialects')]
    public function testCaseFHavingJsonContainsBeforeWhere(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, COUNT(*) c')->from('t')
            ->groupBy('cat')
            ->havingJson('doc')->contains('HJ')
            ->where('a')->equals('W1');

        $result = $query->sql($dialect, true);
        $this->assertInstanceOf(DbPreparedQueryInterface::class, $result);
        $this->assertSame(['W1', 'HJ'], $result->bindings());
        $this->assertStringContainsString($this->q($dialect, 'WHERE `a` = ? GROUP BY'), $result->sql());
    }

    #[DataProvider('dialects')]
    public function testCaseFHavingJsonExtractBeforeWhere(string $dialect): void
    {
        $query = (new DbQuery())->select('cat, COUNT(*) c')->from('t')
            ->groupBy('cat')
            ->havingJson('doc')->extract('$.k')->equals('HJ')
            ->where('a')->equals('W1');

        $result = $query->sql($dialect, true);
        $this->assertInstanceOf(DbPreparedQueryInterface::class, $result);
        $this->assertSame(['W1', 'HJ'], $result->bindings());
    }

    #[DataProvider('dialects')]
    public function testInsertSelectCarriesTheOrderOfItsSelect(string $dialect): void
    {
        $select = (new DbQuery())->select('cat')->from('t')
            ->groupBy('cat')
            ->having('COUNT(*)')->greater('H1')
            ->where('a')->equals('W1');

        $insert = (new DbInsert())->into('target')->fields('cat')->fromSelect($select);

        $result = $insert->sql($dialect, true);
        $this->assertInstanceOf(DbPreparedQueryInterface::class, $result);
        $this->assertSame(['W1', 'H1'], $result->bindings());
    }

    #[DataProvider('dialects')]
    public function testNestedSubqueryKeepsItsOwnOrder(string $dialect): void
    {
        $inner = (new DbQuery())->select('id')->from('h')
            ->groupBy('id')
            ->having('COUNT(*)')->greater('IH')
            ->where('x')->equals('IW');
        $query = (new DbQuery())->select('*')->from('t')
            ->where('a')->equals('W1')
            ->and('id')->in($inner)
            ->and('b')->equals('W2');

        $result = $query->sql($dialect, true);
        $this->assertInstanceOf(DbPreparedQueryInterface::class, $result);
        $this->assertSame(['W1', 'IW', 'IH', 'W2'], $result->bindings());
    }
}
