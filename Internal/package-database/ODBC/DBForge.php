<?php namespace ZN\Database\ODBC;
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
     * Unsupported -- an Access (.mdb/.accdb) database is a file, not
     * something a SQL statement provisions; see DBTool::listDatabases().
     */
    public function createDatabase($dbname, $extras)
    {
        return false;
    }

    /**
     * Unsupported -- see createDatabase().
     */
    public function dropDatabase($dbname)
    {
        return false;
    }

    /**
     * Unsupported -- MS Access has no SQL-level temporary table concept.
     */
    public function createTempTable($table, $columns, $extras)
    {
        return false;
    }

    /**
     * Truncate table
     * 
     * @param string $table
     * 
     * @return string
     */
    public function truncate($table)
    { 
        return 'DELETE FROM '.$table.';'; 
    }

    /**
     * Unsupported -- Access/Jet SQL has no ALTER TABLE...RENAME TO
     * statement; renaming a table requires the DAO/ADOX object model,
     * which is out of reach from a plain SQL string.
     */
    public function renameTable($name, $newName)
    {
        return false;
    }

    /**
     * Unsupported -- Access's AutoNumber seed is not settable through a
     * plain ALTER TABLE statement on its own; use addAutoIncrement()
     * instead, which goes through addAutoIncrementExtras() to set the
     * column to COUNTER(start, 1) in one step.
     */
    public function startAutoIncrement($table, $start = 0, $column = NULL)
    {
        return false;
    }

    /**
     * Add Auto Increment Extras
     *
     * Access/Jet SQL's COUNTER(seed, increment) type (AUTOINCREMENT is a
     * documented synonym) both makes the column auto-incrementing and
     * seeds it in a single ALTER COLUMN statement, unlike MySQL's two-step
     * flow (change the type, then separately reseed it).
     *
     * @param string $table
     * @param string $column
     * @param int    $start
     *
     * @return string
     */
    public function addAutoIncrementExtras($table, $column, $start)
    {
        $start = $start ?: 1;

        return 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $column . ' COUNTER(' . $start . ', 1);';
    }

    /**
     * Add Column
     *
     * Access/Jet SQL requires the COLUMN keyword and adds one column per
     * statement (no parentheses, no comma-separated multi-column form) --
     * the parenthesised form this class would otherwise inherit (correct
     * for Oracle) is not valid Access syntax.
     *
     * @param string $table
     * @param array  $columns
     *
     * @return string
     */
    public function addColumn($table, $columns)
    {
        return 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $this->buildForgeColumnsQuery($columns) . ';';
    }

    /**
     * Drop Column
     *
     * Access/Jet SQL requires the COLUMN keyword.
     *
     * @param string $table
     * @param string $column
     *
     * @return string
     */
    public function dropColumn($table, $column)
    {
        return 'ALTER TABLE ' . $table . ' DROP COLUMN ' . $column . ';';
    }

    /**
     * Modify Column
     *
     * Access/Jet SQL has no MODIFY keyword; column type changes go through
     * ALTER COLUMN.
     *
     * @param string $table
     * @param array  $columns
     *
     * @return string
     */
    public function modifyColumn($table, $columns)
    {
        return 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $this->buildForgeColumnsQuery($columns) . ';';
    }
    
    /**
     * Unsupported -- Access/Jet SQL has no RENAME COLUMN statement. This
     * previously attempted one anyway, and passed its $column array
     * straight into rtrim() (which expects a string), so it threw instead
     * of running; returning false here matches what Access can actually do
     * rather than sending it invalid SQL.
     *
     * @param string $table
     * @param array  $column
     *
     * @return bool
     */
    public function renameColumn($table, $column)
    {
        return false;
    }

    /**
     * Drop index
     *
     * 5.7.4[added]
     * 
     * @param string $indexName
     * @param string $table
     * 
     * @return string
     */
    public function dropIndex($indexName, $table)
    {
        return 'DROP INDEX ' . $indexName . ' ON ' . $table . ';';
    }

    /**
     * Unsupported -- MS Access has no full-text index SQL.
     */
    public function createFulltextIndex($indexName, $table, $columns)
    {
        return false;
    }

    /**
     * Unsupported -- MS Access has no spatial index SQL.
     */
    public function createSpatialIndex($indexName, $table, $columns)
    {
        return false;
    }
}
