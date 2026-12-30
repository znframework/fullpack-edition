<?php namespace ZN\Database\SQLite;
/**
 * ZN PHP Web Framework
 * 
 * "Simplicity is the ultimate sophistication." ~ Da Vinci
 * 
 * @package ZN
 * @license MIT [http://opensource.org/licenses/MIT]
 * @author  Ozan UYKUN [ozan@znframework.com]
 */

use ZN\Database\DriverForge;

class DBForge extends DriverForge
{
    /**
     * Unsupported
     */
    public function extras($extras)
    {
        return NULL;
    }

    /**
     * Unsupported -- a SQLite database is a file; there is no CREATE
     * DATABASE statement, the configured file is created on connect.
     */
    public function createDatabase($dbname, $extras)
    {
        return false;
    }

    /**
     * Unsupported -- see createDatabase(); dropping a SQLite database
     * means deleting its file, not running a SQL statement.
     */
    public function dropDatabase($dbname)
    {
        return false;
    }

    /**
     * Start Auto Increment
     *
     * Seeds sqlite_sequence directly: updates the row if the table already
     * has one (i.e. it already used an INSERT), inserts it otherwise.
     * sqlite_sequence.seq holds the LAST used value, not the next one, so
     * $start - 1 is stored. Keyed by table name alone -- SQLite only
     * allows one INTEGER PRIMARY KEY AUTOINCREMENT column per table, so no
     * column name is needed. SQLite3::exec() (what this goes through) runs
     * a semicolon-separated multi-statement string in full, unlike query().
     *
     * @param string      $table
     * @param int         $start  = 0
     * @param string|null $column = NULL
     *
     * @return string
     */
    public function startAutoIncrement($table, $start = 0, $column = NULL)
    {
        $seq = $start - 1;

        return "UPDATE sqlite_sequence SET seq = $seq WHERE name = '$table';"
             . "INSERT INTO sqlite_sequence (name, seq) SELECT '$table', $seq WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = '$table');";
    }

    /**
     * Unsupported -- SQLite only recognises AUTOINCREMENT on an INTEGER
     * PRIMARY KEY column declared at CREATE TABLE time; it cannot be added
     * to an existing column via ALTER TABLE without rebuilding the table.
     */
    public function addAutoIncrementExtras($table, $column, $start)
    {
        return false;
    }

    /**
     * Unsupported -- SQLite cannot add a primary/foreign key constraint
     * to an existing table via ALTER TABLE; doing so requires rebuilding
     * the table (create a new table with the constraint, copy the data,
     * drop and rename), which is out of scope for a single returned SQL
     * string.
     */
    public function addPrimaryKey($table, $columns, $constraint = NULL)
    {
        return false;
    }

    /**
     * Unsupported -- see addPrimaryKey().
     */
    public function addForeignKey($table, $columns, $reftable, $refcolumn, $constraint = NULL)
    {
        return false;
    }

    /**
     * Unsupported -- SQLite cannot drop a primary/foreign key constraint
     * via ALTER TABLE either, for the same reason as addPrimaryKey().
     */
    public function dropPrimaryKey($table, $constraint = NULL)
    {
        return false;
    }

    /**
     * Unsupported -- see dropPrimaryKey().
     */
    public function dropForeignKey($table, $constraint = NULL)
    {
        return false;
    }
    
    /**
     * Truncate
     * 
     * @param string $table
     * 
     * @return string
     */
    public function truncate($table)
    { 
        return 'DELETE FROM '.$table; 
    }

    /**
     * Unsupported
     */
    public function dropColumn($table, $column)
    {
        return false;
    }

    /**
     * Unsupported
     */
    public function modifyColumn($table, $column)
    {
        return false;
    }

    /**
     * Rename Column
     *
     * Supported since SQLite 3.25 (ALTER TABLE...RENAME COLUMN...TO...).
     *
     * @param string $table
     * @param array  $column
     *
     * @return string
     */
    public function renameColumn($table, $column)
    { 
        return 'ALTER TABLE '.$table.' RENAME COLUMN ' . $this->buildForgeColumnsSyntax($column, 'TO') . ';';
    }

    /**
     * Add column
     *
     * @param string $table
     * @param array  $columns
     * 
     * @return string
     */
    public function addColumn($table, $columns)
    {
        return 'ALTER TABLE ' . $table . ' ADD ' . $this->buildForgeColumnsQuery($columns) . ';';
    }

    /**
     * Drop index
     * 
     * @param string $indexName
     * @param string $table
     * 
     * @return string
     */
    public function dropIndex($indexName, $table)
    {
        return 'DROP INDEX ' . $indexName . ';';
    }

    /**
     * Unsupported -- SQLite full-text search needs a virtual table
     * (CREATE VIRTUAL TABLE ... USING fts5(...)), not a drop-in
     * translation of MySQL's FULLTEXT INDEX syntax.
     */
    public function createFulltextIndex($indexName, $table, $columns)
    {
        return false;
    }

    /**
     * Unsupported -- SQLite spatial indexing needs the SpatiaLite
     * extension, which is not loaded by default.
     */
    public function createSpatialIndex($indexName, $table, $columns)
    {
        return false;
    }
}
