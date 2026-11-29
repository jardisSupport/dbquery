<?php

declare(strict_types=1);

namespace JardisSupport\DbQuery\Tests\Integration\CrossDialect;

use JardisSupport\DbQuery\DbQuery;
use JardisSupport\DbQuery\Tests\Integration\DatabaseConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bindings follow the placeholders of the SQL, however the conditions were called.
 *
 * Class under test: "the binding list follows the call order of the conditions, the SQL follows the
 * clause order". Invariant: WHERE bindings first, then HAVING bindings. The data makes a swap visible:
 * with the values exchanged, the same statement returns a different (empty) result.
 *
 * Fixture: users 1..4 (1, 2, 4 active; 3 inactive; ages 30, 25, 35, 28).
 */
class BindingOrderIntegrationTest extends TestCase
{
    private DatabaseConnection $db;

    protected function setUp(): void
    {
        $this->db = new DatabaseConnection();
    }

    protected function tearDown(): void
    {
        foreach (['mysql', 'mariadb', 'postgres', 'sqlite'] as $dialect) {
            $this->db->dropTestTable($this->connection($dialect), 'users');
        }
    }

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

    private function connection(string $dialect): PDO
    {
        return match ($dialect) {
            'mysql' => $this->db->getMysqlConnection(),
            'mariadb' => $this->db->getMariaDbConnection(),
            'postgres' => $this->db->getPostgresConnection(),
            'sqlite' => $this->db->getSqliteConnection(),
        };
    }

    private function seed(string $dialect): PDO
    {
        $pdo = $this->connection($dialect);
        $this->db->createTestTable($pdo, $dialect, 'users');
        $this->db->insertTestData($pdo, 'users', [
            ['name' => 'John', 'email' => 'john@example.com', 'status' => 'active', 'age' => 30],
            ['name' => 'Jane', 'email' => 'jane@example.com', 'status' => 'active', 'age' => 25],
            ['name' => 'Bob', 'email' => 'bob@example.com', 'status' => 'inactive', 'age' => 35],
            ['name' => 'Alice', 'email' => 'alice@example.com', 'status' => 'active', 'age' => 28],
        ]);

        return $pdo;
    }

    /** @return list<string> */
    private function statuses(PDO $pdo, string $dialect, DbQuery $query): array
    {
        $prepared = $query->orderBy('status')->sql($dialect);
        $stmt = $pdo->prepare($prepared->sql());
        // typed binding: SQLite compares an aggregate with a text parameter as "text > number"
        foreach ($prepared->bindings() as $position => $value) {
            $stmt->bindValue($position + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    #[DataProvider('dialects')]
    public function testHavingBeforeWhereReturnsTheGroupsOfTheFilteredRows(string $dialect): void
    {
        $pdo = $this->seed($dialect);

        // age > 26 keeps John(30), Bob(35), Alice(28): active has 2 rows, inactive 1 -> HAVING COUNT(*) > 1 = active.
        // With swapped values it would read age > 1 and COUNT(*) > 26 and return nothing.
        $query = (new DbQuery())->select('status')->from('users')
            ->groupBy('status')
            ->having('COUNT(*)')->greater(1)
            ->where('age')->greater(26);

        $this->assertSame(['active'], $this->statuses($pdo, $dialect, $query));
    }

    #[DataProvider('dialects')]
    public function testWhereAfterHavingStillFiltersByBothWhereConditions(string $dialect): void
    {
        $pdo = $this->seed($dialect);

        // WHERE status = 'active' AND age > 26 keeps John(30), Alice(28) -> HAVING COUNT(*) > 1 = active.
        $query = (new DbQuery())->select('status')->from('users')
            ->where('status')->equals('active')
            ->groupBy('status')
            ->having('COUNT(*)')->greater(1)
            ->where('age')->greater(26);

        $this->assertSame(['active'], $this->statuses($pdo, $dialect, $query));
    }
}
