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

use ZN\Database\DriverTool;

class DBTool extends DriverTool
{
    /**
     * List Databases
     *
     * Oracle has no direct equivalent of MySQL's multiple databases per
     * server; the closest analogue is the list of schemas (users) visible
     * to the connected account.
     *
     * @return array
     */
    public function listDatabases($query = 'SELECT username FROM all_users ORDER BY username')
    {
        return $this->runListQuery($query);
    }
 
    /**
     * List Tables
     *
     * @return array
     */
    public function listTables($query = 'SELECT table_name FROM user_tables')
    {
        return $this->runListQuery($query);
    }

    /**
     * Unsupported — MySQL's "SHOW TABLE STATUS" has no safe, universal
     * Oracle equivalent (row counts/size rely on optimizer statistics
     * that must be gathered first and are not always current).
     */
    public function statusTables($table)
    {
        return false;
    }

    /**
     * Unsupported — MySQL's OPTIMIZE TABLE has no direct Oracle
     * equivalent; the closest operations (ALTER TABLE ... SHRINK SPACE,
     * ALTER TABLE ... MOVE) need specific tablespace/row-movement
     * settings and can lock the table, so they are not a safe drop-in.
     */
    public function optimizeTables($table)
    {
        return false;
    }

    /**
     * Unsupported — MySQL's REPAIR TABLE has no Oracle equivalent; Oracle
     * handles corruption at the database/block level (RMAN, DBVERIFY),
     * not through a plain SQL statement.
     */
    public function repairTables($table, $query = '', $message = '')
    {
        return false;
    }

    /**
     * Unsupported — porting this would mean a from-scratch Oracle dump
     * (DBMS_METADATA.GET_DDL for structure, per-row SELECTs for data,
     * Oracle's own literal/quoting rules throughout), not a drop-in
     * translation of the MySQL-specific implementation this class would
     * otherwise inherit.
     */
    public function backup($tables, $fileName, $path)
    {
        return false;
    }
}
