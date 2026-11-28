<?php
/**
 * MySQLdumper, адаптированный для EvoPack.
 *
 * Оригинал: Dennis Mozes (mosix.nl), позже дорабатывался под backup-модуль MODX Evolution.
 * Переработан под EvoPack:
 *  - дамп пишется сразу в целевой файл (install/setup.data.sql), без временного
 *    файла в web-доступной assets/backup/;
 *  - плейсхолдер {PREFIX} подставляется на этапе генерации запросов, а не слепым
 *    str_replace по готовому дампу (раньше можно было испортить данные, в которых
 *    встречалось имя таблицы, например в статье про MODX);
 *  - SHOW CREATE TABLE может вернуть квалифицированное имя `database`.`table` —
 *    имя базы отрезается, иначе пакет встанет только в базу с тем же именем;
 *  - значения экранируются через db API ($modx->db->escape), а не addslashes();
 *  - INSERT идут пачками по N строк, чтобы не упереться в max_allowed_packet.
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) { die(); }

class Mysqldumper
{
    /** @var string имя базы */
    public $dbname;
    /** @var string папка, куда пишется setup.data.sql */
    public $folder;

    /** @var array выбранные таблицы */
    protected $_dbtables = array();
    /** @var bool добавлять DROP TABLE IF EXISTS */
    protected $_isDroptables = false;

    public function __construct($dbname, $folder)
    {
        $this->dbname = $dbname;
        $this->folder = rtrim($folder, '/\\') . '/';
        $this->setDroptables(false);
    }

    public function setDroptables($state)
    {
        $this->_isDroptables = (bool)$state;
    }

    public function isDroptables()
    {
        return $this->_isDroptables;
    }

    public function setDBtables($dbtables)
    {
        $this->_dbtables = is_array($dbtables) ? $dbtables : array();
    }

    public function createDump($callBack = '')
    {
        $modx = evolutionCMS();
        $prefix = isset($modx->db->config['table_prefix']) ? (string)$modx->db->config['table_prefix'] : '';
        $lf = "\n";

        $this->_dbtables = array_values(array_unique(array_filter(array_map('trim', $this->_dbtables))));
        if (!count($this->_dbtables)) return false;

        /* в режиме пакета дампим только таблицы этого сайта */
        if ($callBack === 'snapshot' && $prefix !== '') {
            $this->_dbtables = array_values(array_filter($this->_dbtables, function ($t) use ($prefix) {
                return strpos($t, $prefix) === 0;
            }));
            if (!count($this->_dbtables)) return false;
        }

        /* отсеиваем несуществующие таблицы */
        $tables = array();
        foreach ($this->_dbtables as $t) {
            $t = str_replace('`', '', $t);
            $res = $modx->db->query("SHOW TABLES LIKE '" . $modx->db->escape($t) . "'");
            if ($modx->db->getRecordCount($res)) $tables[] = $t;
        }
        if (!count($tables)) return false;

        /* `modx_table` -> `{PREFIX}table`; при пустом префиксе ничего не подменяем */
        if ($prefix !== '') {
            $ph = function ($tbl) use ($prefix) {
                return '`' . str_replace($prefix, '{PREFIX}', $tbl) . '`';
            };
        } else {
            $ph = function ($tbl) {
                return '`' . $tbl . '`';
            };
        }

        $version = $modx->getVersionData();
        $output = "#{$lf}";
        $output .= "# {$modx->config['site_name']} Database Dump{$lf}";
        $output .= "# MODX Evolution Version: {$version['version']}{$lf}";
        $output .= "#{$lf}";
        $output .= "# Host: {$modx->db->config['host']}{$lf}";
        $output .= "# Generation Time: " . $modx->toDateFormat(time()) . $lf;
        $output .= "# Server version: " . $modx->db->getVersion() . $lf;
        $output .= "# PHP Version: " . phpversion() . $lf;
        $output .= "# Database: `{$this->dbname}`{$lf}";
        $output .= "# Table prefix: {PREFIX}{$lf}";
        $output .= "#{$lf}";

        if (!is_dir($this->folder) && !mkdir($this->folder, 0755, true)) return false;
        $fp = @fopen($this->folder . 'setup.data.sql', 'wb');
        if (!$fp) return false;
        fwrite($fp, $output);

        $prefQuoted = $prefix !== '' ? preg_quote($prefix, '/') : null;
        $rowsPerInsert = 100;

        foreach ($tables as $tbl) {
            fwrite($fp, "{$lf}{$lf}# --------------------------------------------------------{$lf}{$lf}");
            fwrite($fp, "#{$lf}# Table structure for table " . $ph($tbl) . "{$lf}#{$lf}{$lf}");

            if ($this->isDroptables()) {
                fwrite($fp, "SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;{$lf}");
                fwrite($fp, "DROP TABLE IF EXISTS " . $ph($tbl) . ";{$lf}");
                fwrite($fp, "SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;{$lf}{$lf}");
            }

            $res = $modx->db->query("SHOW CREATE TABLE `{$tbl}`");
            $row = $modx->db->getRow($res, 'num');
            $create = (string)$row[1];
            /* `database`.`modx_table` -> `modx_table` */
            $create = preg_replace('/^CREATE TABLE `[^`]+`\./i', 'CREATE TABLE `', $create);
            /* реальный префикс -> {PREFIX}: и собственное имя таблицы, и внешние ключи */
            if ($prefQuoted !== null) {
                $create = preg_replace('/`(' . $prefQuoted . '[A-Za-z0-9_]+)`/', '`{PREFIX}\\1`', $create);
            }
            fwrite($fp, $create . ";{$lf}{$lf}");
            fwrite($fp, "#{$lf}# Dumping data for table " . $ph($tbl) . "{$lf}#{$lf}");

            $res = $modx->db->select('*', '`' . $tbl . '`');
            $inInsert = 0;
            $hasRows = false;
            while ($row = $modx->db->getRow($res, 'object')) {
                if ($inInsert === 0) {
                    fwrite($fp, 'INSERT INTO ' . $ph($tbl) . ' VALUES ');
                    $hasRows = true;
                } else {
                    fwrite($fp, ",{$lf}");
                }
                $values = array();
                foreach (get_object_vars($row) as $value) {
                    if (is_null($value)) {
                        $values[] = 'NULL';
                    } else {
                        $value = $modx->db->escape($value);
                        /* переносы строк внутри значений — литералами \n,
                           чтобы инсталлер мог резать дамп по ";\n" */
                        $value = str_replace(array("\r\n", "\r", "\n"), '\\n', $value);
                        $values[] = "'" . $value . "'";
                    }
                }
                fwrite($fp, '(' . implode(',', $values) . ')');
                $inInsert++;
                if ($inInsert >= $rowsPerInsert) {
                    fwrite($fp, ";{$lf}");
                    $inInsert = 0;
                }
            }
            $modx->db->freeResult($res);
            if ($hasRows && $inInsert > 0) fwrite($fp, ";{$lf}");
            if ($hasRows) fwrite($fp, $lf);
        }

        fclose($fp);
        return true;
    }
}
