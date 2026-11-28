<?php
/**
 * EvoPack — сборщик установочных пакетов для MODX Evolution 1.x
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) { die(); }

if (!class_exists('TransAlias')) {
    require_once MODX_BASE_PATH.'assets/plugins/transalias/transalias.class.php';
}

if (!function_exists('convertParamsFromJson')) {
    function convertParamsFromJson($params)
    {
        $json = json_decode($params, true);
        if (is_array($json)) {
            $params = [];
            foreach ($json as $name => $parameter) {
                $parameter = array_shift($parameter);
                $row = '&' . $name . '=' . $parameter['label'] . ';' . $parameter['type'];

                if (in_array($parameter['type'], ['menu', 'list', 'list-multi', 'checkbox', 'radio'])) {
                    $row .= ';' . $parameter['options'];
                }

                if (!empty($_POST['package_opts']['save_property_values'])) {
                    $row .= ';' . $parameter['value'];
                } else {
                    $row .= ';' . $parameter['default'];
                }

                if (!empty($parameter['desc'])) {
                    $row .= ';' . $parameter['desc'];
                }
                $params[] = $row;
            }
            $params = implode(' ', $params);
        }
        return $params;
    }
}

/* Langs */
global $_lang, $modx;
$module_path = str_replace('\\', '/', dirname(__FILE__)) . '/';
include $module_path . 'lang/english.inc.php';


$evopack_lang_defaults = [];
foreach ($_lang as $evopack_key => $evopack_val) {
    if (strpos($evopack_key, 'evopack_') === 0) $evopack_lang_defaults[$evopack_key] = $evopack_val;
}

if ($modx->config['manager_language'] != 'english') {
    $lang_file = $module_path . 'lang/' . $modx->config['manager_language'] . '.inc.php';
    if (file_exists($lang_file)) {
        include $lang_file;
    }
}
foreach ($evopack_lang_defaults as $evopack_key => $evopack_val) {
    if (empty($_lang[$evopack_key])) $_lang[$evopack_key] = $evopack_val;
}

if (class_exists('TransAlias')) {
    $trans = new TransAlias($modx);
    $trans->loadTable('russian', 'Yes');
} else {
    $trans = false;
}

/* ------------------------------------------------------------------ */
/* Helpers                                                            */
/* ------------------------------------------------------------------ */

function evopack_mkdir($path)
{
    if (is_dir($path)) return true;
    return @mkdir($path, 0755, true);
}

function evopack_rmdir($dir)
{
    if (!is_dir($dir)) return;
    foreach (array_diff(scandir($dir), array('.', '..')) as $item) {
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        is_dir($path) ? evopack_rmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}


function evopack_docblock_value($value)
{
    return str_replace(array('*/', "\r\n", "\r", "\n"), array('*&#47;', '<br>', '<br>', '<br>'), (string)$value);
}

function evopack_slug($trans, $name)
{
    if ($trans instanceof TransAlias) {
        return $trans->stripAlias($name, 'lowercase alphanumeric', 'dash');
    }
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$name)), '-');
}

function evopack_categories($modx)
{
    $out = [];
    $res = $modx->db->select('id, category', $modx->getFullTableName('categories'));
    while ($row = $modx->db->getRow($res)) $out[$row['id']] = $row['category'];
    return $out;
}

/* Два элемента с одинаковыми именами не должны молча перезаписывать друг друга */
function evopack_unique_slug($slug, $id, &$used)
{
    $file = $slug;
    $n = 2;
    while (isset($used[$file])) $file = $slug . '-' . $n++;
    $used[$file] = $id;
    return $file;
}

function getDirContents($dir, &$results = array())
{
    foreach (scandir($dir) as $value) {
        $path = realpath($dir . DIRECTORY_SEPARATOR . $value);
        if (!is_dir($path)) {
            $results[] = $path;
        } else if ($value != "." && $value != "..") {
            getDirContents($path, $results);
            $results[] = $path;
        }
    }
    return array_reverse($results);
}

/* ------------------------------------------------------------------ */
/* Конфигурация типов элементов                                       */
/* ------------------------------------------------------------------ */

$element_types = array(
    'templates' => array(
        'tab' => 'tabTemplates', 'icon' => 'fa fa-newspaper-o',
        'title' => $_lang['templates'], 'a' => 16,
        'table' => 'site_templates', 'name_field' => 'templatename',
        'content_field' => 'content', 'is_php' => false, 'export_type' => 'template',
    ),
    'tvs' => array(
        'tab' => 'tabTemplateVariables', 'icon' => 'fa fa-list-alt',
        'title' => $_lang['tmplvars'], 'a' => 301,
        'table' => 'site_tmplvars', 'name_field' => 'name',
        'content_field' => '', 'is_php' => false, 'export_type' => 'tv',
    ),
    'chunks' => array(
        'tab' => 'tabChunks', 'icon' => 'fa fa-th-large',
        'title' => $_lang['htmlsnippets'], 'a' => 78,
        'table' => 'site_htmlsnippets', 'name_field' => 'name',
        'content_field' => 'snippet', 'is_php' => false, 'export_type' => 'chunk',
    ),
    'snippets' => array(
        'tab' => 'tabSnippets', 'icon' => 'fa fa-code',
        'title' => $_lang['snippets'], 'a' => 22,
        'table' => 'site_snippets', 'name_field' => 'name',
        'content_field' => 'snippet', 'is_php' => true, 'export_type' => 'snippet',
    ),
    'plugins' => array(
        'tab' => 'tabPlugins', 'icon' => 'fa fa-plug',
        'title' => $_lang['plugins'], 'a' => 102,
        'table' => 'site_plugins', 'name_field' => 'name',
        'content_field' => 'plugincode', 'is_php' => true, 'export_type' => 'plugin',
    ),
    'modules' => array(
        'tab' => 'tabModules', 'icon' => 'fa fa-cubes',
        'title' => $_lang['modules'], 'a' => 108,
        'table' => 'site_modules', 'name_field' => 'name',
        'content_field' => 'modulecode', 'is_php' => true, 'export_type' => 'module',
    ),
);

/* Служебные таблицы в пакеты не включаем: пользователи, логи, сессии */
$evopack_prefix = $modx->db->config['table_prefix'];
$evopack_service_tables = array(
    $evopack_prefix . 'active_users',
    $evopack_prefix . 'event_log',
    $evopack_prefix . 'manager_log',
    $evopack_prefix . 'manager_users',
    $evopack_prefix . 'session',
    $evopack_prefix . 'user_attributes',
    $evopack_prefix . 'user_groups',
    $evopack_prefix . 'user_messages',
    $evopack_prefix . 'user_roles',
    $evopack_prefix . 'user_settings',
    $evopack_prefix . 'web_groups',
    $evopack_prefix . 'web_users',
    $evopack_prefix . 'web_user_attributes',
    $evopack_prefix . 'webgroup_names',
);

/* ------------------------------------------------------------------ */
/* Экспорт элементов одного типа в install/assets/<folder>/*.tpl      */
/* ------------------------------------------------------------------ */

function evopack_export_elements($modx, $trans, $folder, $ch_name, $cfg, $categories)
{
    global $_lang;
    $tbl = $modx->getFullTableName($cfg['table']);
    $out = array();
    $used = array();

    foreach ($_POST[$ch_name] as $id) {
        $id = (int)$id;
        if (!$id) continue;

        $res = $modx->db->select('*', $tbl, 'id=' . $id, '', 1);
        $row = $modx->db->getRow($res);
        if (!$row) continue;

        $name = $row[$cfg['name_field']];
        $slug = evopack_slug($trans, $name);
        if ($slug === '') $slug = $cfg['folder'] . '-' . $id;
        $file = evopack_unique_slug($slug, $id, $used);

        $props = '';
        if (!empty($row['properties']) && in_array($ch_name, array('snippets', 'modules', 'plugins'), true)) {
            $props = convertParamsFromJson($row['properties']);
        }

        $cat = (!empty($row['category']) && isset($categories[$row['category']]))
            ? $categories[$row['category']]
            : $_lang['evopack_module_no_category'];

        $internal = array();
        switch ($cfg['export_type']) {
            case 'chunk':
                $internal['@modx_category'] = $cat;
                $internal['@overwrite'] = 'true';
                break;
            case 'snippet':
                $internal['@modx_category'] = $cat;
                $internal['@overwrite'] = 'true';
                $internal['@properties'] = $props;
                break;
            case 'tv':
                $internal['@name'] = $name;
                $internal['@caption'] = $row['caption'];
                $internal['@input_type'] = $row['type'];
                $internal['@modx_category'] = $cat;
                $internal['@input_default'] = $row['default_text'];
                $internal['@input_options'] = $row['elements'];
                break;
            case 'template':
                $internal['@modx_category'] = $cat;
                $internal['@overwrite'] = 'true';
                $internal['@save_sql_id_as'] = $slug . '_SQL_ID';
                break;
            case 'module':
                $internal['@modx_category'] = $cat;
                $internal['@properties'] = $props;
                $internal['@guid'] = $row['guid'];
                $internal['@shareparams'] = '1';
                $internal['@overwrite'] = 'true';
                break;
            case 'plugin':
                $internal['@events'] = $modx->db->getValue(
                    'SELECT GROUP_CONCAT(se.`name` SEPARATOR \',\') FROM ' . $modx->getFullTableName('site_plugin_events') . ' pe'
                    . ' LEFT JOIN ' . $modx->getFullTableName('system_eventnames') . ' se ON se.`id` = pe.`evtid`'
                    . ' WHERE pe.`pluginid` = ' . (int)$row['id']
                );
                $internal['@modx_category'] = $cat;
                $internal['@properties'] = $props;
                $internal['@disabled'] = !empty($row['disabled']) ? 'true' : 'false';
                $internal['@overwrite'] = 'true';
                break;
        }

        $text = $cfg['is_php'] ? '//<?php' . PHP_EOL : '';
        $text .= '/**' . PHP_EOL;
        $text .= ' * ' . $name . PHP_EOL;
        $text .= ' *' . PHP_EOL;
        $text .= ' * ' . evopack_docblock_value(!empty($row['description']) ? $row['description'] : $name) . PHP_EOL;
        $text .= ' *' . PHP_EOL;
        $text .= ' * @category    ' . $cfg['export_type'] . PHP_EOL;
        foreach ($internal as $k => $v) {
            $text .= ' * @internal    ' . $k . ($v !== '' && $v !== null ? ' ' . evopack_docblock_value($v) : '') . PHP_EOL;
        }
        $text .= ' * @internal    @installset base' . PHP_EOL;
        $text .= ' */' . PHP_EOL;
        $text .= ($cfg['content_field'] !== '' ? $row[$cfg['content_field']] : '') . PHP_EOL;

        $path = $folder . 'install/assets/' . $cfg['folder'] . '/';
        evopack_mkdir($path);
        file_put_contents($path . $file . '.tpl', $text);
        $out[] = array('id' => $id, 'name' => $name);
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* AJAX: содержимое подпапки assets/                                  */
/* ------------------------------------------------------------------ */

if (isset($_POST['path'])) {
    $assets_root = realpath(MODX_BASE_PATH . 'assets/');
    $path = realpath($_POST['path']);
    /* отдаём содержимое только внутри assets/, иначе листинг всей файловой системы */
    if ($path === false || $assets_root === false || strpos($path, $assets_root) !== 0) exit();

    $path .= (substr($path, -1) === DIRECTORY_SEPARATOR ? '' : DIRECTORY_SEPARATOR);
    $dirs = array();
    $files = array();
    foreach (scandir($path) as $as) {
        if ($as === '.' || $as === '..') continue;
        if (is_dir($path . $as)) $dirs[] = $as;
        else $files[] = $as;
    }
    foreach ($dirs as $as) {
        echo '<p style="margin-bottom:0;"><label>'
            . '<input type="checkbox" name="files[]" value="' . htmlspecialchars($path . $as . '/', ENT_QUOTES) . '" class="form-check-input files"></label> '
            . '<a href="javascript:void(0);" class="view_folder" data-path="' . htmlspecialchars($path . $as . '/', ENT_QUOTES) . '">'
            . '<i class="fa fa-folder-o FilesFolder"></i> ' . htmlspecialchars($as, ENT_QUOTES) . '</a></p>';
    }
    foreach ($files as $as) {
        echo '<p style="margin-bottom:0;"><label style="margin:0; cursor:pointer;">'
            . '<input type="checkbox" name="files[]" class="form-check-input files" value="' . htmlspecialchars($path . $as, ENT_QUOTES) . '"> '
            . '<i class="fa fa-file-o FilesPage"></i> ' . htmlspecialchars($as, ENT_QUOTES) . '</label></p>';
    }
    exit();
}

/* ------------------------------------------------------------------ */
/* Сборка пакета                                                      */
/* ------------------------------------------------------------------ */

$evopack_message = '';
$evopack_error = '';

if (isset($_POST['generate'])) {
    /* имя пакета: только безопасные символы, никакого "../" и shell-метасимволов */
    $name = isset($_POST['name']) ? trim($_POST['name']) : '';
    $name = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $name);
    $name = trim($name, '.');
    if ($name === '' || $name === '..') $name = 'untitled_pack_' . time();
    if (strlen($name) > 64) $name = substr($name, 0, 64);

    $folder = __DIR__ . '/' . $name . '/';
    $categories = evopack_categories($modx);
    $selected_any = false;

    foreach ($element_types as $ch_name => $cfg) {
        if (!empty($_POST[$ch_name]) && is_array($_POST[$ch_name])) {
            if (evopack_export_elements($modx, $trans, $folder, $ch_name, $cfg, $categories)) {
                $selected_any = true;
            }
        }
    }

    if (!empty($_POST['tables']) && is_array($_POST['tables'])) {
        $tables = array_diff(array_map('strval', $_POST['tables']), $evopack_service_tables);
        $tables = array_values(array_filter($tables));
        if (count($tables)) {
            include_once $module_path . 'classes/dumper.php';
            $dbase = trim($modx->db->config['dbase'], '`');
            $dumper = new Mysqldumper($dbase, $folder . 'install/');
            $dumper->setDBtables($tables);
            $dumper->setDroptables(true);
            if (!$dumper->createDump('snapshot')) {
                $evopack_error .= $_lang['evopack_module_nothing_dumped'] . '<br>';
            } else {
                $selected_any = true;
            }
        }
    }

    if (!$selected_any) {
        evopack_rmdir($folder);
        $evopack_error = $_lang['evopack_module_nothing_selected'];
    } else {
        $packs_dir = __DIR__ . '/packs/';
        evopack_mkdir($packs_dir);
        $zip = new ZipArchive();
        $zip_name = $packs_dir . $name . '.zip';

        if ($zip->open($zip_name, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            if (!empty($_POST['files']) && is_array($_POST['files'])) {
                $zips = array();
                foreach ($_POST['files'] as $s) {
                    $s = realpath($s);
                    if ($s === false) continue;
                    /* в пакет попадают только файлы из assets/ */
                    if (strpos($s, realpath(MODX_BASE_PATH . 'assets/')) !== 0) continue;
                    $zips[] = $s;
                    if (is_dir($s)) {
                        foreach (getDirContents($s) as $a) $zips[] = $a;
                    }
                }
                $zips = array_unique($zips);
                foreach ($zips as $f) {
                    $f2 = str_replace(MODX_BASE_PATH, '', $f);
                    $f2 = str_replace('\\', '/', $f2);
                    if (is_dir($f)) $zip->addEmptyDir($name . '/' . $f2);
                    else $zip->addFile($f, $name . '/' . $f2);
                }
            }

            /* сам пакет без ведущих слэшей — так его понимают все распаковщики */
            foreach (getDirContents($folder) as $sources) {
                $f1 = str_replace('\\', '/', str_replace(__DIR__, '', $sources));
                $f1 = ltrim($f1, '/');
                if (is_dir($sources)) $zip->addEmptyDir($f1);
                else $zip->addFile($sources, $f1);
            }
            $zip->close();
            evopack_rmdir($folder);

            $evopack_message = $_lang['evopack_module_package_created']
                . ' <a href="../assets/modules/evopack/packs/' . rawurlencode($name) . '.zip">'
                . htmlspecialchars($name . '.zip', ENT_QUOTES) . '</a>';
        } else {
            evopack_rmdir($folder);
            $evopack_error = $_lang['evopack_module_zip_error'];
        }
    }
}

$heading_panel = '<div class="panel-heading">'
    . '<span class="panel-title">'
    . '<a class="accordion-toggle" id="toggle_[+type+]_[+cat+]_" href="#collapse_[+type+]_[+cat+]_" title="">'
    . '<span class="category_name"><strong>[+name+]</strong></span>'
    . '</a></span></div>';

$tplRow = '<li style="padding-left:15px !important;">'
    . '<div class="rTable"><div class="rTableRow"><div class="mainCell elements_description">'
    . '<label class="form-check form-check-label">'
    . '<input type="checkbox" name="[+ch_name+][]" class="form-check-input [+ch_name+]" value="[+id+]"> '
    . '<a class="man_el_name" href="index.php?a=[+a+]&amp;id=[+id+]" target="_blank" style="padding-left:0;">'
    . '<b class="text-primary">[+name+]</b> <small>([+id+])</small> <span class="elements_descr">[+description+]</span>'
    . '</a></label></div></div></div></li>';
?>
<html>
    <head>
        <title><?=$_lang['evopack_module_title'];?></title>
        <meta name="viewport" content="initial-scale=1.0,user-scalable=no,maximum-scale=1,width=device-width" />
        <meta http-equiv="Content-Type" content="text/html; charset=<?=$modx->config['modx_charset'];?>" />
        <script src="media/script/jquery/jquery.min.js" type="text/javascript"></script>
        <script type="text/javascript" src="media/script/tabpane.js"></script>
        <link rel="stylesheet" type="text/css" href="<?=$modx->config['site_manager_url'];?>media/style/default/css/styles.min.css" />
        <style>
            .text-primary,td{font-size: 0.8125rem !important; cursor:pointer;}
        </style>
    </head>
    <body class="sectionBody">
        <h1><i class="fa fa-th"></i><?=$_lang['evopack_module_h1'];?></h1>
        <form method="post" action="" onsubmit="return evopackCheckForm();">
            <div class="tab-pane " id="docManagerPane">
                <script type="text/javascript">
                    tpResources = new WebFXTabPane(document.getElementById('docManagerPane'));
                </script>

                <div class="tab-page" id="tabGeneral">
                    <h2 class="tab"><i class="fa fa-home"></i> <?=$_lang['evopack_module_main'];?></h2>
                    <script type="text/javascript">tpResources.addTabPage(document.getElementById('tabGeneral'));</script>
                    <div class="tab-body">
                        <?php if ($evopack_message) { ?><div class="alert alert-success"><?=$evopack_message?></div><?php } ?>
                        <?php if ($evopack_error) { ?><div class="alert alert-danger"><?=$evopack_error?></div><?php } ?>

                        <h3><?=$_lang['evopack_module_build_package'];?></h3>
                        <p id="el">
                            <?=$_lang['templates'];?> - <b id="templates">0</b>
                            <?=$_lang['tmplvars'];?> - <b id="tvs">0</b>
                            <?=$_lang['htmlsnippets'];?> - <b id="chunks">0</b>
                            <?=$_lang['snippets'];?> - <b id="snippets">0</b>
                            <?=$_lang['plugins'];?> - <b id="plugins">0</b>
                            <?=$_lang['modules'];?> - <b id="modules">0</b>
                            <?=$_lang['files_files'];?> - <b id="files">0</b>
                            <?=$_lang['evopack_module_tables'];?> - <b id="tables">0</b>
                        </p>
                        <input type="hidden" name="generate" value="1">

                        <fieldset class="package-options">
                            <legend><?=$_lang['evopack_module_options']?></legend>
                            <p><label><input type="checkbox" name="package_opts[save_property_values]" value="1"><?=$_lang['evopack_module_save_property_values']?></label></p>
                        </fieldset>

                        <div style="position:relative;">
                            <input type="text" name="name" placeholder="<?=$_lang['evopack_module_enter_package_name'];?>">
                            <input type="submit" value="<?=$_lang['evopack_module_build_a_package'];?>" style="position: absolute;right: 0;top: 0; z-index:22;">
                        </div>
                        <hr>
                        <h3><?=$_lang['evopack_module_formed_packages'];?></h3>
                        <?php
                        $fol = is_dir(__DIR__ . '/packs/') ? scandir(__DIR__ . '/packs/') : array();
                        if (count($fol) == 2) {
                            echo $_lang['evopack_module_no_formated_package'];
                        } else {
                            foreach ($fol as $as) {
                                if ($as != '.' && $as != '..' && $as != 'index.html') {
                                    echo '<p><a href="../assets/modules/evopack/packs/' . rawurlencode($as) . '">' . htmlspecialchars($as, ENT_QUOTES) . '</a></p>';
                                }
                            }
                        }
                        ?>
                    </div>
                </div>

<?php foreach ($element_types as $ch_name => $cfg) { ?>
                <div class="tab-page" id="<?=$cfg['tab']?>">
                    <h2 class="tab"><i class="<?=$cfg['icon'];?>"></i> <?=$cfg['title'];?></h2>
                    <script type="text/javascript">tpResources.addTabPage(document.getElementById('<?=$cfg['tab'];?>'));</script>
                    <div class="panel-group">
                        <div class="resourceTable">
                            <?php
                            $res = $modx->db->query(
                                'SELECT c.`category`, e.`category` AS cat FROM ' . $modx->getFullTableName($cfg['table']) . ' e'
                                . ' LEFT JOIN ' . $modx->getFullTableName('categories') . ' c ON c.`id` = e.`category`'
                                . ' GROUP BY e.`category` ORDER BY e.`category`'
                            );
                            while ($row = $modx->db->getRow($res)) {
                                $cat_name = $row['category'] ? $row['category'] : $_lang['evopack_module_no_category'];
                                echo strtr($heading_panel, array(
                                    '[+type+]' => $ch_name,
                                    '[+cat+]' => (int)$row['cat'],
                                    '[+name+]' => htmlspecialchars($cat_name, ENT_QUOTES),
                                ));
                                echo '<div id="collapse_' . $ch_name . '_' . (int)$row['cat'] . '_" class="panel-collapse collapse in" aria-expanded="true">';
                                echo '<ul class="elements" style="column-count: 1; margin-top: 5px;">';
                                $res2 = $modx->db->select('*', $modx->getFullTableName($cfg['table']), 'category=' . (int)$row['cat'], 'name');
                                while ($row2 = $modx->db->getRow($res2)) {
                                    echo strtr($tplRow, array(
                                        '[+id+]' => (int)$row2['id'],
                                        '[+a+]' => $cfg['a'],
                                        '[+name+]' => htmlspecialchars($row2[$cfg['name_field']], ENT_QUOTES),
                                        '[+description+]' => htmlspecialchars($row2['description'], ENT_QUOTES),
                                        '[+ch_name+]' => $ch_name,
                                    ));
                                }
                                echo '</ul></div>';
                            }
                            ?>
                        </div>
                    </div>
                </div>
<?php } ?>

                <div class="tab-page" id="tabFiles">
                    <h2 class="tab"><i class="fa fa-file"></i> <?=$_lang['files_files'];?></h2>
                    <script type="text/javascript">tpResources.addTabPage(document.getElementById('tabFiles'));</script>
                    <div class="tab-body">
                        <?php
                        $assets = MODX_BASE_PATH . 'assets/';
                        $evopack_dirs = array();
                        $files_web = array();
                        foreach (scandir($assets) as $as) {
                            if ($as === '.' || $as === '..') continue;
                            if (is_dir($assets . $as)) $evopack_dirs[] = $as;
                            else $files_web[] = $as;
                        }
                        foreach ($evopack_dirs as $as) {
                            echo '<p style="margin-bottom:0;margin-left:15px;"><label>'
                                . '<input type="checkbox" name="files[]" value="' . htmlspecialchars($assets . $as . '/', ENT_QUOTES) . '" class="form-check-input files"></label> '
                                . '<a href="javascript:void(0);" class="view_folder" data-path="' . htmlspecialchars($assets . $as . '/', ENT_QUOTES) . '">'
                                . '<i class="fa fa-folder-o FilesFolder"></i> ' . htmlspecialchars($as, ENT_QUOTES) . '</a></p>';
                        }
                        foreach ($files_web as $as) {
                            echo '<p style="margin-bottom:0;margin-left:15px;"><label style="margin:0; cursor:pointer;">'
                                . '<input type="checkbox" name="files[]" class="form-check-input files" value="' . htmlspecialchars($assets . $as, ENT_QUOTES) . '"> '
                                . '<i class="fa fa-file-o FilesPage"></i> ' . htmlspecialchars($as, ENT_QUOTES) . '</label></p>';
                        }
                        ?>
                    </div>
                </div>

                <div class="tab-page" id="tabTables">
                    <h2 class="tab"><i class="fa fa-database"></i> <?=$_lang['evopack_module_tables'];?></h2>
                    <script type="text/javascript">tpResources.addTabPage(document.getElementById('tabTables'));</script>
                    <div class="tab-body">
                        <div class="alert alert-info"><?=$_lang['evopack_module_tables_hint'];?></div>
                        <div class="table-responsive">
                            <table class="table data nowrap">
                                <thead>
                                    <tr>
                                        <td><label class="form-check-label"><input type="checkbox" name="chkselall" class="form-check-input" onclick="selectAll();" /> <?=$_lang['evopack_module_select_all'];?></label></td>
                                        <td class="text-xs-center"><?=$_lang['database_table_records'];?></td>
                                        <td class="text-xs-center"><?=$_lang['database_table_datasize'];?></td>
                                        <td width="1%"></td>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php
                                $dbase = trim($modx->db->config['dbase'], '`');
                                $sql = "SHOW TABLE STATUS FROM `{$dbase}` LIKE '" . $modx->db->escape($evopack_prefix) . "%'";
                                $rs = $modx->db->query($sql);
                                $total = 0;
                                while ($db_status = $modx->db->getRow($rs)) {
                                    $tname = $db_status['Name'];
                                    $size = $db_status['Data_length'] + $db_status['Index_length'];
                                    $total += $size;
                                    $protected = in_array($tname, $evopack_service_tables, true);
                                    echo '<tr>';
                                    if ($protected) {
                                        echo '<td><label class="form-check-label text-muted">'
                                            . '<input type="checkbox" disabled title="' . htmlspecialchars($_lang['evopack_module_table_protected'], ENT_QUOTES) . '" /> '
                                            . '<span class="text-muted"><b>' . htmlspecialchars($tname, ENT_QUOTES) . '</b></span></label></td>';
                                    } else {
                                        echo '<td><label class="form-check form-check-label">'
                                            . '<input type="checkbox" name="tables[]" class="form-check-input" value="' . htmlspecialchars($tname, ENT_QUOTES) . '" /> '
                                            . '<b class="text-primary">' . htmlspecialchars($tname, ENT_QUOTES) . '</b></label></td>';
                                    }
                                    echo '<td class="text-xs-right">' . (int)$db_status['Rows'] . '</td>';
                                    echo '<td class="text-xs-right">' . $modx->nicesize($size) . '</td>';
                                    echo '<td class="text-xs-center">' . (!empty($db_status['Comment'])
                                        ? '<i class="fa fa-info-circle" title="' . htmlspecialchars($db_status['Comment'], ENT_QUOTES) . '"></i>' : '') . '</td>';
                                    echo '</tr>';
                                }
                                ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td class="text-xs-right"><?=$_lang['database_table_totals'];?></td>
                                        <td colspan="2" class="text-xs-right"><b><?=$modx->nicesize($total);?></b></td>
                                        <td>&nbsp;</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </form>
        <style>
            .opened > a{font-weight:700;}
            .sub_catalog{margin-left:25px;}
            #el b{padding-right:30px;}
            .resourceTable ul.elements{margin:0 !important;}
            .resourceTable .panel-title>a{padding: 5px 2.25rem !important;}
            #tabFiles .subchecked > label > input { background-color: rgba(0,0,0,0.15); border-color: #ccc; }
            .sectionBody fieldset.package-options { margin: 0 0 1rem; padding-top: 0.375rem !important; }
            .package-options legend { box-shadow: none; border: none; width: auto; background: none; margin: 0; }
            .package-options label { margin: 0; }
            .package-options > :last-child { margin-bottom: 0; }
        </style>
        <script>
            $(document).on('change','.form-check-input',function(){
                $('#templates').html($('.templates:checked').length);
                $('#tvs').html($('.tvs:checked').length);
                $('#chunks').html($('.chunks:checked').length);
                $('#snippets').html($('.snippets:checked').length);
                $('#plugins').html($('.plugins:checked').length);
                $('#modules').html($('.modules:checked').length);
                $('#files').html($('.files:checked').length);
                $('#tables').html($('input[name="tables[]"]:checked').length);
            });

            /* selectAll больше не потерянная функция: работает и не цепляет заблокированные служебные таблицы */
            function selectAll() {
                var on = $('input[name="chkselall"]').prop('checked');
                $('input[name="tables[]"]:not(:disabled)').prop('checked', on);
                $('#tables').html($('input[name="tables[]"]:checked').length);
            }

            function evopackCheckForm() {
                var total = $('input[name="templates[]"]:checked, input[name="tvs[]"]:checked, input[name="chunks[]"]:checked,'
                    + ' input[name="snippets[]"]:checked, input[name="plugins[]"]:checked, input[name="modules[]"]:checked,'
                    + ' input[name="files[]"]:checked, input[name="tables[]"]:checked').length;
                if (!total) {
                    alert("<?=$_lang['evopack_module_nothing_selected'];?>");
                    return false;
                }
                return true;
            }

            $(document).on('click','.view_folder',function(){
                var $self = $(this), $parent = $self.parent();

                if ($parent.hasClass('opened')) {
                    $parent.next().slideUp(200, function() {
                        $(this).prev().removeClass('opened');
                    });
                    } else {
                    var $subcatalog = $parent.next('.sub_catalog');

                    if ($subcatalog.length) {
                        $subcatalog.slideDown(200);
                        $parent.addClass('opened');
                        } else {
                        (function($parent) {
                            $parent.addClass('opened');
                            $.ajax({
                                type: "POST",
                                url: location.href,
                                data: { path: $self.data('path')}
                                }).done(function(result) {
                                $('<div class="sub_catalog" style="display: none;">'+result+'</div>').insertAfter($parent).slideDown(200);
                            });
                        })($parent);
                    }
                }
            });

            $.fn.cascadeToggleParent = function(isChecked) {
                return this.each(function() {
                    if (!isChecked) {
                        isChecked = $(this).children('p').children('label').children(':checked').length + $(this).children('.subchecked').length > 0;
                    }
                    $(this).prev('p').toggleClass('subchecked', isChecked);
                    $(this).parent('.sub_catalog').cascadeToggleParent(isChecked);
                });
            };

            $(document).on('change', 'input[name="files[]"]', function() {
                $(this).closest('.sub_catalog').cascadeToggleParent(false);
            });
        </script>
    </body>
</html>
