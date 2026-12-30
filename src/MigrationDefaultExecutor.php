<?php declare(strict_types = 1);

namespace ShipMonk\Doctrine\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;

/**
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
class MigrationDefaultExecutor implements MigrationExecutor
{

    private Connection $connection;

    public function __construct(
        Connection $connection,
    )
    {
        $this->connection = $connection;
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @param WrapperParameterTypeArray $types
     */
    public function executeQuery(
        string $statement,
        array $params = [],
        array $types = [],
    ): Result
    {
        return $this->connection->executeQuery($statement, $params, $types);
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

}
