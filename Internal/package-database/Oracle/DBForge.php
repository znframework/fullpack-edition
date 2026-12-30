<?php namespace ZN\Database\Oracle;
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
     * Unsupported -- Oracle has no single CREATE DATABASE statement the way
     * MySQL does; provisioning a new database/pluggable database is a
     * DBA-level operation (DBCA, datafile paths, etc.), not a drop-in SQL
     * translation.
     */
    public function createDatabase($dbname, $extras)
    {
        return false;
    }

    /**
     * Unsupported -- see createDatabase(); dropping an Oracle database is
     * an administrative operation, not a plain SQL statement.
     */
    public function dropDatabase($dbname)
    {
        return false;
    }

    /**
     * Create Temporary Table
     * 
     * @param string $tabşe
     * @param array  $columns
     * @param string $extras
     * 
     * @return string
     */
    public function createTempTable($table, $columns, $extras)
    {
        return 'CREATE GLOBAL TEMPORARY TABLE ' . $this->createTableColumnsSyntax($table, $columns, $extras) .  ' ON COMMIT PRESERVE ROWS;';
    }

    /**
     * Start Auto Increment
     *
     * Reseeds the sequence that addAutoIncrementExtras() creates for this
     * table+column, using the same naming convention
     * ({table}_{column}_seq). Only valid for Oracle 18c+, which is the
     * first version to support ALTER SEQUENCE...RESTART; older Oracle has
     * no way to reseed an existing sequence without dropping and
     * recreating it.
     *
     * @param string      $table
     * @param int         $start  = 0
     * @param string|null $column = NULL
     *
     * @return string
     */
    public function startAutoIncrement($table, $start = 0, $column = NULL)
    {
        $sequence = $this->autoIncrementSequenceName($table, $column ?: 'id');

        return 'ALTER SEQUENCE ' . $sequence . ' RESTART START WITH ' . $start . ';';
    }

    /**
     * Add Auto Increment Extras
     *
     * Oracle has no column-type keyword for auto-increment; it is built
     * from a sequence plus a BEFORE INSERT trigger that fills the column
     * only when the caller left it NULL. Both DDL statements are wrapped
     * in one anonymous PL/SQL block (via EXECUTE IMMEDIATE) so the whole
     * thing is still a single statement oci_execute() can run.
     *
     * The sequence/trigger names follow a fixed {table}_{column}_seq /
     * _trg convention -- startAutoIncrement() assumes the same names when
     * reseeding later. On very long table/column names this can exceed
     * Oracle's identifier length limit (30 bytes pre-12.2, 128 bytes
     * 12.2+); this is not checked here.
     *
     * @param string $table
     * @param string $column
     * @param int    $start
     *
     * @return string
     */
    public function addAutoIncrementExtras($table, $column, $start)
    {
        $start    = $start ?? 1;
        $sequence = $this->autoIncrementSequenceName($table, $column);
        $trigger  = $this->autoIncrementTriggerName($table, $column);

        return 'BEGIN '
             . "EXECUTE IMMEDIATE 'CREATE SEQUENCE " . $sequence . ' START WITH ' . $start . " INCREMENT BY 1'; "
             . "EXECUTE IMMEDIATE 'CREATE OR REPLACE TRIGGER " . $trigger . ' BEFORE INSERT ON ' . $table . ' FOR EACH ROW WHEN (NEW.' . $column . ' IS NULL) BEGIN SELECT ' . $sequence . '.NEXTVAL INTO :NEW.' . $column . " FROM dual; END;'; "
             . 'END;';
    }

    /**
     * Protected sequence name for an auto-increment column
     */
    protected function autoIncrementSequenceName($table, $column)
    {
        return strtolower($table) . '_' . strtolower($column) . '_seq';
    }

    /**
     * Protected trigger name for an auto-increment column
     */
    protected function autoIncrementTriggerName($table, $column)
    {
        return strtolower($table) . '_' . strtolower($column) . '_trg';
    }

    /**
     * Drop Column
     *
     * Oracle requires the COLUMN keyword -- the bare 'DROP col' form this
     * class would otherwise inherit (correct for MySQL) is not valid
     * Oracle syntax.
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
     * Oracle requires the column definition to be wrapped in parentheses --
     * the bare 'MODIFY col type' form this class would otherwise inherit
     * (correct for MySQL) is not valid Oracle syntax.
     *
     * @param string $table
     * @param array  $columns
     *
     * @return string
     */
    public function modifyColumn($table, $columns)
    {
        return 'ALTER TABLE ' . $table . ' MODIFY (' . $this->buildForgeColumnsQuery($columns) . ');';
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
        return 'ALTER TABLE '.$table.' RENAME COLUMN '.key($column).' TO '.current($column).';';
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
    public function dropIndex($indexName, $table = NULL)
    {
        return 'DROP INDEX ' . $indexName . ';';
    }

    /**
     * Unsupported -- Oracle Text full-text indexing needs
     * INDEXTYPE IS CTXSYS.CONTEXT plus its own preference setup, not a
     * drop-in translation of MySQL's FULLTEXT INDEX syntax.
     */
    public function createFulltextIndex($indexName, $table, $columns)
    {
        return false;
    }

    /**
     * Unsupported -- Oracle Spatial needs INDEXTYPE IS MDSYS.SPATIAL_INDEX
     * plus USER_SDO_GEOM_METADATA entries, not a drop-in translation of
     * MySQL's SPATIAL INDEX syntax.
     */
    public function createSpatialIndex($indexName, $table, $columns)
    {
        return false;
    }
}
