<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/** Ergebnis einer Abfrage: entschlüsselt mit Vault verschlüsselte Felder beim Lesen. */
class Statement extends \PDOStatement
{
    protected function __construct()
    {
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        return $row === false ? false : Vault::openRow($row);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        foreach ($rows as $i => $row) {
            $rows[$i] = Vault::openRow($row);
        }
        return $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $v = parent::fetchColumn($column);
        return Vault::isSealed($v) ? Vault::open($v) : $v;
    }
}
