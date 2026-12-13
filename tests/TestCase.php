<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Paths;
use App\Update\Updater;
use PDO;

/** Basis: jedes Testobjekt bekommt ein eigenes, temporäres storage/. */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/mmc-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/storage', 0777, true);
        Paths::setStorage($this->tmp . '/storage');
    }

    protected function tearDown(): void
    {
        Paths::setStorage(null);
        Database::setInstance(null);
        Updater::removeTree($this->tmp);
        parent::tearDown();
    }

    /** SQLite-Datenbank im Speicher, mit Präfix – reicht für Migrator und Audit. */
    protected function sqlite(string $prefix = 't_'): Database
    {
        $db = new Database(new PDO('sqlite::memory:'), $prefix);
        Database::setInstance($db);
        return $db;
    }

    /** Erstellt ein ZIP mit den angegebenen Einträgen (Name => Inhalt). */
    protected function makeZip(string $file, array $entries): string
    {
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            if (str_ends_with($name, '/')) {
                $zip->addEmptyDir(rtrim($name, '/'));
            } else {
                $zip->addFromString($name, $content);
            }
        }
        $zip->close();
        return $file;
    }
}
