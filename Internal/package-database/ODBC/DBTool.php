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

use ZN\Database\DriverTool, Config;

class DBTool extends DriverTool
{
    /**
     * List Databases
     *
     * An Access (.mdb/.accdb) connection has no concept of multiple
     * databases the way MySQL does — the connected file IS the database —
     * so, like SQLite, this returns the single configured name.
     *
     * @return array
     */
    public function listDatabases($query = '')
    {
        return [Config::get('Database', 'database')['database']];
    }

    /**
     * List Tables
     *
     * MS Access exposes no SQL-queryable information_schema or system
     * table, so this goes through the ODBC driver manager's own catalog
     * function (ODBC\DB::tableNames(), via DB::nativeTableNames()) instead
     * of a SELECT.
     *
     * @return array
     */
    public function listTables($query = '')
    {
        return $this->differentConnection->nativeTableNames() ?? [];
    }

    /**
     * Unsupported — see Oracle\DBTool::statusTables() for the same
     * reasoning; Access has no "SHOW TABLE STATUS" analogue either.
     */
    public function statusTables($table)
    {
        return false;
    }

    /**
     * Unsupported — compacting a .mdb/.accdb is a file-level operation
     * done through the Access engine itself, not a SQL statement reachable
     * over ODBC.
     */
    public function optimizeTables($table)
    {
        return false;
    }

    /**
     * Unsupported — see optimizeTables(); Access has no SQL-level REPAIR
     * TABLE equivalent either.
     */
    public function repairTables($table, $query = '', $message = '')
    {
        return false;
    }

    /**
     * Unsupported — same reasoning as Oracle\DBTool::backup(): this would
     * need its own from-scratch implementation, not a translation of the
     * MySQL-specific one this class would otherwise inherit.
     */
    public function backup($tables, $fileName, $path)
    {
        return false;
    }
}
