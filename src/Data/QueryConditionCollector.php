<?php

declare(strict_types=1);

namespace JardisSupport\DbQuery\Data;

use JardisSupport\Contract\DbQuery\DbDeleteBuilderInterface;
use JardisSupport\Contract\DbQuery\DbQueryBuilderInterface;
use JardisSupport\Contract\DbQuery\DbUpdateBuilderInterface;

/**
 * Central Collector for Query Conditions and Bindings
 *
 * Collects WHERE, HAVING and EXISTS conditions along with their parameter bindings.
 * Provides unique parameter name generation for safe query building.
 *
 * This class maintains chronological order of all conditions regardless of type
 * (standard, JSON, etc.) and manages parameter bindings centrally.
 *
 * Binding order: `bindings()` returns the bindings in the order of the `?` in the generated SQL -
 * all WHERE bindings, then all HAVING bindings - independent of the order in which the conditions
 * were called (HAVING before or between WHERE conditions is allowed).
 *
 * Invariant for callers: `addBinding()` is called BEFORE the `add*Condition()` of the condition the
 * binding belongs to. The binding waits in a buffer until that call takes it over into the WHERE list
 * (`addWhereCondition()`, `addExistsCondition()`) or the HAVING list (`addHavingCondition()`). A binding
 * without a following condition stays behind all others.
 */
class QueryConditionCollector
{
    /** @var array<int, string|array{
     *     type: string,
     *     container: DbQueryBuilderInterface|DbUpdateBuilderInterface|DbDeleteBuilderInterface,
     *     closeBracket: ?string
     * }> WHERE conditions
     */
    private array $whereConditions = [];

    /** @var array<int, string|array{
     *     type: string,
     *     container: DbQueryBuilderInterface|DbUpdateBuilderInterface|DbDeleteBuilderInterface,
     *     closeBracket: ?string
     * }> HAVING conditions
     */
    private array $havingConditions = [];

    /** @var array<int, mixed> Bindings of the WHERE conditions, in call order */
    private array $whereBindings = [];

    /** @var array<int, mixed> Bindings of the HAVING conditions, in call order */
    private array $havingBindings = [];

    /** @var array<int, mixed> Bindings added, waiting for the condition they belong to */
    private array $pendingBindings = [];

    /**
     * Generates a positional parameter placeholder
     *
     * Gibt immer '?' zurück für positional parameters.
     * Dies garantiert deterministisches SQL über Requests hinweg,
     * da die Query-Struktur (nicht die Parameter-Namen) das SQL definiert.
     *
     * @return string The positional parameter placeholder '?'
     */
    public function generateParamName(): string
    {
        return '?';
    }

    // ==================== WHERE Conditions ====================

    /**
     * Adds a WHERE condition to the collection
     *
     * @param string $condition The complete condition string
     * @return void
     */
    public function addWhereCondition(string $condition): void
    {
        if ($condition === '') {
            return;
        }

        $this->whereConditions[] = $condition;
        $this->takeOverPendingBindings($this->whereBindings);
    }

    /**
     * Returns all collected WHERE conditions
     *
     * @return array<int, string|array{
     *     type: string,
     *     container: DbQueryBuilderInterface|DbUpdateBuilderInterface|DbDeleteBuilderInterface,
     *     closeBracket: ?string
     * }>
     */
    public function whereConditions(): array
    {
        return $this->whereConditions;
    }

    // ==================== HAVING Conditions ====================

    /**
     * Adds a HAVING condition to the collection
     *
     * @param string $condition The complete condition string
     * @return void
     */
    public function addHavingCondition(string $condition): void
    {
        if ($condition === '') {
            return;
        }

        $this->havingConditions[] = $condition;
        $this->takeOverPendingBindings($this->havingBindings);
    }

    /**
     * Returns all collected HAVING conditions
     *
     * @return array<int, string|array{
     *     type: string,
     *     container: DbQueryBuilderInterface|DbUpdateBuilderInterface|DbDeleteBuilderInterface,
     *     closeBracket: ?string
     * }>
     */
    public function havingConditions(): array
    {
        return $this->havingConditions;
    }

    // ==================== EXISTS Conditions ====================

    /**
     * Adds an EXISTS or NOT EXISTS condition
     *
     * @param string $type Type of condition (EXISTS or NOT EXISTS)
     * @param DbQueryBuilderInterface|DbUpdateBuilderInterface|DbDeleteBuilderInterface $query The subquery
     * @param string|null $closeBracket Optional closing bracket(s)
     * @return void
     */
    public function addExistsCondition(
        string $type,
        DbQueryBuilderInterface|DbUpdateBuilderInterface|DbDeleteBuilderInterface $query,
        ?string $closeBracket = null
    ): void {
        $this->whereConditions[] = [
            'type' => $type,
            'container' => $query,
            'closeBracket' => $closeBracket
        ];
        $this->takeOverPendingBindings($this->whereBindings);
    }

    // ==================== Bindings ====================

    /**
     * Adds a binding for a parameter
     *
     * The binding waits until the condition it belongs to is added (`add*Condition()` follows).
     * The order of `bindings()` is the order of the ? in the SQL.
     *
     * @param mixed $value The value to bind
     * @return void
     */
    public function addBinding(mixed $value): void
    {
        $this->pendingBindings[] = $value;
    }

    /**
     * Returns all collected bindings in the order of the placeholders: WHERE, HAVING, then loose ones
     *
     * @return array<int, mixed> Indexed array of binding values
     */
    public function bindings(): array
    {
        return array_merge($this->whereBindings, $this->havingBindings, $this->pendingBindings);
    }

    /**
     * Moves the waiting bindings to the end of the given list
     *
     * @param array<int, mixed> $target WHERE or HAVING binding list
     */
    private function takeOverPendingBindings(array &$target): void
    {
        if ($this->pendingBindings === []) {
            return;
        }

        $target = array_merge($target, $this->pendingBindings);
        $this->pendingBindings = [];
    }
}
