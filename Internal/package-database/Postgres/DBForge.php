<?php namespace ZN\Database\Postgres;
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
     * Start Auto Increment
     *
     * Reseeds the sequence that addAutoIncrementExtras() creates for this
     * table+column, assuming Postgres' own SERIAL/BIGSERIAL naming
     * convention ({table}_{column}_seq) -- the same one it would have used
     * had the column been declared BIGSERIAL at CREATE TABLE time.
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

        return 'ALTER SEQUENCE ' . $sequence . ' RESTART WITH ' . $start . ';';
    }

    /**
     * Add Auto Increment Extras
     *
     * Postgres has no column-type keyword for retrofitting an existing
     * column (BIGSERIAL only works at CREATE TABLE time); the real
     * equivalent is a sequence the column's DEFAULT pulls from, with
     * ownership transferred to the column so it gets dropped along with
     * it. Three statements, semicolon-separated -- Postgres' simple query
     * protocol (what pg_query() uses) runs each one in turn.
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

        return 'CREATE SEQUENCE IF NOT EXISTS ' . $sequence . ' START WITH ' . $start . ';'
             . 'ALTER SEQUENCE ' . $sequence . ' OWNED BY ' . $table . '.' . $column . ';'
             . 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $column . " SET DEFAULT nextval('" . $sequence . "');";
    }

    /**
     * Protected sequence name for an auto-increment column
     */
    protected function autoIncrementSequenceName($table, $column)
    {
        return strtolower($table) . '_' . strtolower($column) . '_seq';
    }

    /**
     * Modify Column
     * 
     * @param string $table
     * @param array  $column
     * 
     * @return string
     */
    public function modifyColumn($table, $column)
    {
        $col = key($column); $values = (array) current($column); $query = '';
        
        foreach( $values as $value )
        {
            $type = preg_match('/(NULL|DEFAULT|CONSTRAINT|EXISTS|UNIQUE|KEY|BIGSERIAL)/i', $value ?? '') ? 'SET' : 'TYPE';

            $query .= 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $this->buildForgeColumnsSyntax([$col => [$value]], $type) . ';';
        }

        return $query;
    }


    /**
     * Rename Column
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
     * Add Column
     * 
     * @param string $table
     * @param array  $column
     * 
     * @return string
     */
    public function addColumn($table, $columns)
    {
        return 'ALTER TABLE ' . $table . ' ADD ' . $this->buildForgeColumnsQuery($columns) . ';';
    }

    /**
     * Drop Column
     *
     * Postgres requires the COLUMN keyword -- the bare 'DROP col' form
     * this class would otherwise inherit (correct for MySQL) is not valid
     * Postgres syntax.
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
     * Unsupported -- Postgres full-text search is built on tsvector/GIN
     * indexes (CREATE INDEX ... USING GIN (to_tsvector(...))), not a
     * drop-in translation of MySQL's FULLTEXT INDEX syntax.
     */
    public function createFulltextIndex($indexName, $table, $columns)
    {
        return false;
    }

    /**
     * Unsupported -- Postgres spatial indexing needs the PostGIS
     * extension and a GiST index (CREATE INDEX ... USING GIST (...)), not
     * a drop-in translation of MySQL's SPATIAL INDEX syntax.
     */
    public function createSpatialIndex($indexName, $table, $columns)
    {
        return false;
    }
}
