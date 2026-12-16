<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;

/**
 * The binary collation that makes MySQL / MariaDB compare keys byte for byte (REQ-RUNTIME-003 rule 5): route names,
 * locales and redirect source paths are case-sensitive, so `/Old` and `/old` are two rows.
 *
 * MariaDB gets `utf8mb4_nopad_bin`, MySQL 8 `utf8mb4_0900_bin` (both NO PAD), older MySQL platforms `utf8mb4_bin`.
 * PostgreSQL and SQLite compare exactly already and get nothing. The storages also re-check every key in PHP (`===`).
 *
 * Stateless.
 *
 * @internal
 */
final class ExactCollation
{
    public const MYSQL_NOPAD = 'utf8mb4_0900_bin';

    public const MARIADB_NOPAD = 'utf8mb4_nopad_bin';

    public const MYSQL_PAD_FALLBACK = 'utf8mb4_bin';

    /**
     * The `platformOptions` to add to a key column, empty when the platform compares exactly.
     *
     * @return array{platformOptions?: array{charset: string, collation: string}}
     */
    public static function columnOptions(?AbstractPlatform $platform): array
    {
        $collation = match (true) {
            $platform instanceof MariaDBPlatform       => self::MARIADB_NOPAD,
            $platform instanceof MySQL80Platform       => self::MYSQL_NOPAD,
            $platform instanceof AbstractMySQLPlatform => self::MYSQL_PAD_FALLBACK,
            default                                    => null,
        };

        return $collation === null ? [] : ['platformOptions' => ['charset' => 'utf8mb4', 'collation' => $collation]];
    }
}
