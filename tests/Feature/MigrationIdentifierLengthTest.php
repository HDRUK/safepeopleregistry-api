<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests run on SQLite, which accepts index names of any length, but MySQL rejects identifiers
 * over 64 characters. Laravel builds index names from the table and column names, so long
 * names can pass CI and still fail to migrate in every deployed environment.
 *
 * Foreign key names can't be checked here: SQLite doesn't keep them.
 */
class MigrationIdentifierLengthTest extends TestCase
{
    private const MYSQL_MAX_IDENTIFIER_LENGTH = 64;

    public function test_every_index_name_fits_mysqls_identifier_limit(): void
    {
        $tooLong = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                if (strlen($index['name']) > self::MYSQL_MAX_IDENTIFIER_LENGTH) {
                    $tooLong[] = "{$table}: {$index['name']} (" . strlen($index['name']) . ')';
                }
            }
        }

        $this->assertSame([], $tooLong, 'Give these indexes an explicit name of 64 characters or fewer.');
    }
}
