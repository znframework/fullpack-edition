<?php namespace ZN\Database\SQLServer;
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
     * Create Temporary Table
     *
     * T-SQL has no TEMPORARY keyword; a session-scoped temporary table is
     * named with a '#' prefix instead.
     *
     * @param string $table
     * @param array  $columns
     * @param string $extras
     *
     * @return string
     */
    public function createTempTable($table, $columns, $extras)
    {
        return 'CREATE TABLE ' . $this->createTableColumnsSyntax('#' . $table, $columns, $extras);
    }

    /**
     * Start Auto Increment
     *
     * Reseeds the table's IDENTITY column. No column name is needed: SQL
     * Server allows at most one IDENTITY column per table, so DBCC
     * CHECKIDENT is keyed by table alone.
     *
     * @param string      $table
     * @param int         $start  = 0
     * @param string|null $column = NULL
     *
     * @return string
     */
    public function startAutoIncrement($table, $start = 0, $column = NULL)
    {
        return "DBCC CHECKIDENT ('" . $table . "', RESEED, " . $start . ");";
    }

    /**
     * Unsupported -- SQL Server only lets IDENTITY be set when a column is
     * created; it cannot be added to an existing column via ALTER COLUMN,
     * only by recreating the column (or the whole table), which is out of
     * scope for a single returned SQL string.
     */
    public function addAutoIncrementExtras($table, $column, $start)
    {
        return false;
    }
    
    /**
     * Rename column
     * 
     * @param string $table
     * @param array  $column
     * 
     * @return string
     */
    public function renameColumn($table, $column)
    { 
        return "sp_rename '$table." . key($column) . "', '" . current($column) . "', 'COLUMN';";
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
        return 'DROP INDEX ' . $table . '.' . $indexName . ';';
    }

    /**
     * Rename Table
     * 
     * @param string $name
     * @param string $newname
     * 1
     * @return string
     */
    public function renameTable($name, $newName)
    {
        return "sp_rename '$name', '$newName';";
    }

    /**
     * Add Column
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
     * MOdify Column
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
     * Drop Column
     * 
     * @param string $table
     * @param array  $columns
     * 
     * @return string
     */
    public function dropColumn($table, $column)
    {
        return 'ALTER TABLE ' . $table . ' DROP COLUMN ' . $column . ';';
    }

    /**
     * Create index
     *
     * 5.7.4[added]
     * 
     * @param string $indexName
     * @param string $table
     * @param string $columns
     * 
     * @return string
     */
    public function createFulltextIndex($indexName, $table, $columns)
    {
        return false;
    }

    /**
     * Unsupported -- SQL Server spatial indexes need a geometry/geography
     * column plus bounding-box/grid parameters
     * (CREATE SPATIAL INDEX ... USING GEOMETRY_GRID WITH
     * (BOUNDING_BOX = (...))) that this method's signature (index name,
     * table, columns) has no way to supply.
     */
    public function createSpatialIndex($indexName, $table, $columns)
    {
        return false;
    }
}
