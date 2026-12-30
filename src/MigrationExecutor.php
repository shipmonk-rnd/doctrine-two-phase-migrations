<?php declare(strict_types = 1);

namespace ShipMonk\Doctrine\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;

/**
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
interface MigrationExecutor
{

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @param WrapperParameterTypeArray $types
     */
    public function executeQuery(
        string $statement,
        array $params = [],
        array $types = [],
    ): Result;

    public function getConnection(): Connection;

}
