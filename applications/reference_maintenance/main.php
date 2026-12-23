<?php
namespace php_active_record;
/* References Maintenance: a web page for the References maintenance tasks (see update_resources/connectors/do_reference_mtce.php)
   http://localhost:81/eol_php8_code/applications/reference_maintenance/main.php
   The command line keeps working as before; this page runs the same tasks:
   - Status: our master sources.tsv (references.tsv before Nov 27, 2026) vs Zenodo's latest version (References, concept 22776838), the unmappable list
   - Reports (no password): compare_master_with_zenodo, sync_unmappable_identifiers_with_datasets (dry run: [Check the unmappable list against the datasets],
     every ID with the datasets that cite it),
     sync_zenodo_references (dry run), utility_report_duplicate_identifiers_from_master
   - Changes (the maintenance tools password, TERMS_MTCE_PASSWORD in config/environments/<env>.php, + a confirm box):
     sync_unmappable_identifiers_with_datasets, sync_zenodo_references, upload_file_toZenodo ("publish": 1)
   - (Dec 21, 2026) [Check all processed datasets]: under each "upload" command, [Run task: upload_DMTraits_2Zenodo] (the password + a confirm box) runs exactly
     that command (process_legacy_dwca.php, in update_resources/connectors): a DRAFT of the dataset's new version on Zenodo, never published from this page.
   - Data Manager files ([Browse File]): preview, then apply:
     update_master_references_with_datamanager_supplied_file_of_unmappable_identifiers, fix_duplicate_issue_in_master_references
   For now this page runs only on the Mac (local), not on eol-archive (editors.eol.org): see the check below. The command line works everywhere.
*/
// Mac only, for now: anywhere else (eol-archive) the page only says it isn't available (404). MY_ENV comes from the Docker .env: 'development' on the Mac,
// 'production' on eol-archive. Read directly, not $GLOBALS['ENV_NAME'], which a web request can override (?ENV_NAME=...).
if(getenv('MY_ENV') !== 'development') { http_response_code(404); exit("<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>References Maintenance</title></head><body><p>This page is not available in production.</p></body></html>"); }
include_once(dirname(__FILE__) . "/../../config/environment.php");
ini_set('error_reporting', false);
ini_set('display_errors', false);
$GLOBALS['ENV_DEBUG'] = false;
require_library('connectors/ZenodoTraitBankAPI');
require_library('connectors/GenerateTB_Files_Functions');
require_library('connectors/ReferenceMaintenanceAPI');

const REF_CONCEPT_ID = '22776838';
$res_dir      = CONTENT_RESOURCE_LOCAL_PATH;                                 // where the tasks write their reports (as on the command line)
$upload_dir   = CONTENT_RESOURCE_LOCAL_PATH . "Reference_maintenance/uploads/"; // the Data Manager files uploaded on this page
$zenodo_url   = "https://zenodo.org/records/" . REF_CONCEPT_ID;               // the concept: always resolves to the latest version
$github_url   = "https://github.com/EOL/unmappable_reference_identifiers";
$terms_page   = "../terms_maintenance/main.php";
$api_class    = defined('REFERENCES_MTCE_TEST_CLASS') ? REFERENCES_MTCE_TEST_CLASS : __NAMESPACE__ . '\ReferenceMaintenanceAPI'; // tests only: a stand-in
$check_class  = defined('DATASETS_CHECK_TEST_CLASS') ? DATASETS_CHECK_TEST_CLASS : __NAMESPACE__ . '\ZenodoTraitBankAPI'; // tests only: a stand-in
$has_password = defined('TERMS_MTCE_PASSWORD') && TERMS_MTCE_PASSWORD !== ''; // one "maintenance tools" password for the Terms and References pages
$download_re  = array( // the only files [Download] serves, all in the resources folder
    '/^(sources|references)_22776838_compare_zenodo_record\d+_\d{8}_\d{6}\.tsv$/', // references_*: made before the Nov 27, 2026 rename
    '/^(sources|references)_duplicate_identifiers_\d{8}\.tsv$/',
    '/^unmappable_identifiers_sync_\d{8}_\d{6}\.tsv$/',
    '/^(sources|references)_22776838_(replaced_citations|removed_duplicates|zenodo_sync)_[\d_-]+\.tsv$/',
    '/^sources_22776838_dm_result_\d{8}_\d{6}\.tsv$/', // (Dec 1, 2026) the result of a Data Manager's file, to give back to her
    '/^unmappable_identifiers\.tsv$/',
    '/^(dm_apply|publish|zenodo_changes_apply|missing_apply)_\d{8}_\d{6}\.log$/', // (Dec 21, 2026) the saved log of a change (run_task)
);
// (Dec 21, 2026) the largest Data Manager file the page takes, in MB (was 20 MB, from the page's first version: not a technical limit).
// 50 MB takes e.g. TreatmentBank's Sources.tsv (46.6 MB, 124,910 rows; its preview takes about 1 second). The servers allow 2000 MB (php.ini of
// docker_eol_connectors); editors.eol.org is behind Cloudflare, which takes uploads up to 100 MB. Bigger files: the command line (no limit).
$dm_max_mb = 50;
$dm_kinds = array( // Data Manager file kinds: task, accepted headers, options (param => label)
    'add'    => array('label' => 'Citations to add (the filled-in unmappable list, or references_add_template.tsv)',
                      'task' => 'update_master_references_with_datamanager_supplied_file_of_unmappable_identifiers',
                      'headers' => array(array('identifier', 'status', 'citation'), array('identifier', 'citation'),                   // (Nov 27, 2026) citation; full_reference,
                                         array('identifier', 'status', 'full_reference'), array('identifier', 'full_reference')), // its old name, is also accepted
                      'options' => array('skip_unmappable_update_YN' => 'new references, not on our unmappable list (leave the list as is)',
                                         'replace_existing_YN'       => 'replace citations that differ from the master',
                                         'no_upload_YN'              => "don't upload to Zenodo yet: another change follows")),
    'remove' => array('label' => 'Rows to delete (references_remove_template.tsv)',
                      'task' => 'fix_duplicate_issue_in_master_references',
                      'headers' => array(array('identifier', 'citation', 'master_row'), array('identifier', 'full_reference', 'master_row')),
                      'options' => array('no_upload_YN' => "don't upload to Zenodo yet: another change follows")),
);

function is_downloadable($name) { foreach($GLOBALS['download_re'] as $re) if(preg_match($re, $name)) return true; return false; }
function report_path($name)
{   // (Dec 8, 2026) where a report file is: sources_history/, unmappable_history/, else the resources folder (e.g. unmappable_identifiers.tsv). null if none.
    // $name is a plain file name that passed is_downloadable(), never a path
    foreach(array('sources_history/', 'unmappable_history/', 'Reference_maintenance/logs/', '') as $sub) if(is_file($GLOBALS['res_dir'] . $sub . $name)) return $GLOBALS['res_dir'] . $sub . $name;
    return null;
}

// [Download]: only the report files above
if(isset($_GET['download'])) {
    $name = (string) $_GET['download'];
    if(!is_downloadable($name) || !($path = report_path($name))) { http_response_code(404); exit("Not found"); }
    header('Content-Type: ' . (preg_match('/\.log$/', $name) ? 'text/plain' : 'text/tab-separated-values') . '; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function run_task($param, $log_name = '')
{   // runs a do_reference_mtce.php task in-process; returns array(result, the printed output as plain text)
    // (Dec 21, 2026) $log_name, e.g. 'dm_apply': the log is also saved, as Reference_maintenance/logs/<log_name>_<date>.log, so the reason
    // of a failure is kept after the page is closed (on Dec 21 an upload to Zenodo stopped, and its reason was only on the page)
    set_time_limit(0);
    $class = $GLOBALS['api_class'];
    ob_start();
    try { $func = new $class($param); $ret = $func->start(); }
    catch(\Throwable $e) { $ret = false; echo "\nERROR: " . $e->getMessage() . "\n"; }
    $log = ob_get_clean();
    $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", $log)));
    if($log_name !== '') {
        $dir = $GLOBALS['res_dir'] . "Reference_maintenance/logs/";
        if(!is_dir($dir)) @mkdir($dir, 0777, true);
        $name = $log_name . "_" . date("Ymd_His") . ".log";
        if(@file_put_contents($dir . $name, $log . "\n") !== false) $log .= "\n\nThis log is saved as [$name]";
    }
    return array($ret, $log);
}
function zenodo_failure($log)
{   // (Dec 21, 2026) the log lines that say why an upload to Zenodo stopped, for the page
    preg_match_all('/^\s*((?:ERROR|STOP|NOTE: Zenodo may|Zenodo could not|No open draft|Cannot (?:get|list))\b.*)$/m', $log, $m);
    return $m[1] ? "<br>Why: <code>" . implode("</code><br><code>", array_map(fn($x) => h($x), array_unique($m[1]))) . "</code>" : '';
}
function saved_log_link($log)
{   // (Dec 21, 2026) [Download] for the saved log named at the end of $log, if any
    return preg_match('/This log is saved as \[([^\]]+)\]$/', $log, $m) && is_downloadable($m[1]) && report_path($m[1])
         ? "<p>Log: " . h($m[1]) . " <a class='button' href='main.php?download=" . rawurlencode($m[1]) . "'>Download</a></p>" : '';
}
function command_boxes($text)
{   // each "php ..." command line in $text, in its own box with a [Copy] button (to paste on the command line,
    // in the container's update_resources/connectors folder)
    preg_match_all('/^\s*(php [^\n]+?)\s*$/m', $text, $m);
    if(!$m[1]) return '';
    $h = "<p><b>Commands to run</b> (click [Copy], then paste in the container, in <code>update_resources/connectors</code>):</p>";
    foreach(array_unique($m[1]) as $cmd)
        $h .= "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h($cmd) . "</code></div>";
    return $h;
}
function redownload_cmd($concept_id, $title)
{   // the command that downloads one dataset's raw files again from Zenodo's latest version (as printed by the dataset checks)
    $json = json_encode(array('concept_id' => (string) $concept_id, 'redownload_zip_file_YN' => 1, 'task' => 'download_only', 'what' => (string) $title), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_APOS);
    return "php generate_csv_new_model.php _ '" . str_replace(array('":', ',"'), array('": ', ', "'), $json) . "'";
}
function redownload_boxes($items)
{   /* (Dec 17, 2026) for each dataset to download again: its command with [Copy], and under it a [Re-download] button that runs exactly that
       command (action 'redownload'), as Terms Maintenance's "OR you can click this button". $items: array(array(concept_id, title, Zenodo's latest record or '')) */
    if(!$items) return '';
    $h = "<p><b>Commands to run</b> (click [Copy], then paste in the container, in <code>update_resources/connectors</code>):</p>";
    foreach($items as [$cid, $title, $expect])
        $h .= "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(redownload_cmd($cid, $title)) . "</code></div>"
            . "<form method='post' action='main.php' onsubmit='return busy(this);'>Or click this button "
            . "<input type='hidden' name='action' value='redownload'><input type='hidden' name='concept_id' value='" . h($cid) . "'><input type='hidden' name='expect' value='" . h($expect) . "'>"
            . "<input type='submit' value='Re-download' title='Downloads " . h($title) . " again from Zenodo'>, does exactly the same."
            . "<span class='wait'> Downloading " . h($title) . " from Zenodo. This can take a few minutes<span class='dots' aria-hidden='true'><span>.</span><span>.</span><span>.</span></span></span></form>";
    return $h;
}
function dm_upload_cmd($cid, $title, $folder, $source, $publish = false)
{   // (Dec 21, 2026) the upload command of a Data Managers' dataset, as ZenodoTraitBankAPI::check_processed_TraitBank_datasets() prints it ('upload_cmd');
    // returns array(the command line, its JSON). The task itself checks everything again (group, title, folder, latest record, processed_record_id).
    $json = '{"task": "upload_DMTraits_2Zenodo", "name": "' . str_replace(array('"', "'", '\\'), '', $title) . '", "folder": "' . $folder . '", "source_record": ' . (int) $source
          . ($publish ? ', "publish": 1' : '') . '}';
    return array("php process_legacy_dwca.php _ '$json'", $json);
}
function dm_upload_box($x)
{   /* (Dec 21, 2026) one "upload" dataset of [Check all processed datasets]: its command with [Copy], and under it [Run task: upload_DMTraits_2Zenodo],
       which runs exactly that command (action 'dm_draft'): a draft on Zenodo, not published. As [Re-download], but it writes to Zenodo, so: password + confirm. */
    $title = $x['title'] ?? '';
    return "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h($x['upload_cmd']) . "</code></div>"
         . change_form('dm_draft', 'Run task: upload_DMTraits_2Zenodo',
               "Make a DRAFT of a new version of \"$title\" on Zenodo, with our processed files (made from record {$x['latest']})?\n\n"
             . "It is NOT published: you review the draft on Zenodo first, then publish it with the command shown after this.",
               array('concept_id' => $x['concept_id'] ?? '', 'folder' => $x['folder'] ?? '', 'source_record' => $x['latest'] ?? ''),
               "Or click this button for <b>" . h($title) . "</b> (does exactly the same): ");
}
function community_dataset($concept_id)
{   // (Dec 17, 2026) the title of a dataset of the traitbank community that our pipeline downloads (from TB_files/TraitBank_datasets.csv, as last saved
    // by the checks), or null: an unknown ID or a "TraitBank from DwCA" record (made by us, never downloaded) can't be re-downloaded from this page
    $csv = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/TraitBank_datasets.csv";
    if(!($fh = @fopen($csv, 'r'))) return null;
    $fields = fgetcsv($fh, 0, ',', '"', ''); $title = null;
    while(($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $r = array_combine($fields, array_pad($row, count($fields), ''));
        if((string) $r['concept_id'] === (string) $concept_id && ($r['group'] ?? '') !== 'from_dwca') { $title = $r['title']; break; }
    }
    fclose($fh);
    return $title;
}
function ids_table($ids)
{   // (Dec 8, 2026) every ID of the unmappable-list check, with the datasets that cite it: the changes first (remove, add, to master), then the ones kept
    if(!$ids) return '';
    $order = array('remove' => 0, 'add' => 1, 'to master' => 2, 'keep' => 3);
    usort($ids, fn($a, $b) => $order[$a['action']] <=> $order[$b['action']]); // usort is stable in PHP 8: list order kept within each action
    $n = array_count_values(array_column($ids, 'action'));
    $h = "<p><b>Every ID</b> (" . number_format(count($ids)) . "): " . implode(", ", array_map(fn($a) => number_format($n[$a]) . " $a", array_keys(array_intersect_key($order, $n)))) . "</p>"
       . "<div class='ids'><table class='ids'><tr><th>Action</th><th>Identifier</th><th>Why</th><th>Datasets that cite it</th></tr>";
    foreach($ids as $r) {
        $by = array(); foreach($r['datasets'] as $c => $title) $by[] = h($title !== '' ? $title : 'untitled') . " <small>(" . h($c) . ")</small>";
        $h .= "<tr class='" . ($r['action'] == 'keep' ? '' : 'change') . "'><td>" . h($r['action']) . "</td><td class='id'>" . h($r['id']) . "</td><td>" . h($r['reason']) . "</td><td>"
            . ($by ? implode("<br>", $by) : "<span class='bad'>none</span>") . "</td></tr>";
    }
    return $h . "</table></div>";
}
function log_box($log, $open = false) { return "<details" . ($open ? " open" : "") . "><summary>Full log</summary><pre>" . h($log) . "</pre></details>"; }
function files_in_log($log)
{   // [Download] links for the report files the task wrote (the ones named in its output)
    preg_match_all('#[A-Za-z0-9_.-]+\.tsv#', $log, $m);
    $links = array();
    foreach(array_unique($m[0]) as $name) if(is_downloadable($name) && report_path($name))
        $links[] = h($name) . " <a class='button' href='main.php?download=" . rawurlencode($name) . "'>Download</a>";
    return $links ? "<p>Files: <br>" . implode("<br>", $links) . "</p>" : '';
}
function password_ok(&$out)
{   // the maintenance tools password; adds the reason to $out if it's not OK
    if(!$GLOBALS['has_password']) { $out .= "<p class='bad'>Changes are disabled: the maintenance tools password (TERMS_MTCE_PASSWORD) isn't set in config/environments/" . h($GLOBALS['ENV_NAME'] ?? '') . ".php. Nothing was changed.</p>"; return false; }
    if(!hash_equals(TERMS_MTCE_PASSWORD, (string) ($_POST['password'] ?? ''))) { $out .= "<p class='bad'>Wrong password. Nothing was changed.</p>"; return false; }
    return true;
}
function change_form($action, $button, $confirm, $hidden = array(), $extra = '')
{   // a form for a change: password + confirm box
    $h = "<input type='hidden' name='action' value='" . h($action) . "'>";
    foreach($hidden as $k => $v) $h .= "<input type='hidden' name='" . h($k) . "' value='" . h($v) . "'>";
    return "<form method='post' action='main.php' class='change' onsubmit=\"if(!confirm(" . h(json_encode($confirm)) . ")) return false; busy(this);\">$h$extra"
         . "<input type='password' name='password' placeholder='maintenance tools password' required autocomplete='off'> "
         . "<input type='submit' value='" . h($button) . "'><span class='wait'> Please wait. Working<span class='dots' aria-hidden='true'><span>.</span><span>.</span><span>.</span></span></span></form>";
}
function status()
{   // our master vs Zenodo's latest version, and the unmappable list; reads files + one Zenodo look-up, changes nothing
    $s = array();
    $files = glob(CONTENT_RESOURCE_LOCAL_PATH . "TB_files/" . REF_CONCEPT_ID . "_*/input_files/sources.tsv");
    $s['master'] = $files ? $files[0] : null;
    $s['rows'] = $s['master'] ? max(0, count(file($s['master'], FILE_SKIP_EMPTY_LINES)) - 1) : null;
    $rec = CONTENT_RESOURCE_LOCAL_PATH . "TB_files/" . REF_CONCEPT_ID . ".record_id";
    $s['local_record'] = is_file($rec) ? trim(file_get_contents($rec)) : '';
    $list = CONTENT_RESOURCE_LOCAL_PATH . "unmappable_identifiers.tsv";
    $s['unmappable'] = is_file($list) ? max(0, count(file($list, FILE_SKIP_EMPTY_LINES)) - 1) : null;
    $s['zenodo'] = null; $s['identical'] = null;
    ob_start();
    try {
        $api = new ReferenceMaintenanceAPI(array('task' => 'status'));
        if($latest = $api->get_zenodo_info_using_conceptID(REF_CONCEPT_ID, 0)) {
            $s['zenodo'] = array('id' => (string) $latest['id']);
            foreach($latest['files'] as $f) if($api->local_zenodo_file_name(REF_CONCEPT_ID, basename($f['key'])) == 'sources.tsv' && $s['master']) // also references.tsv, its old name, and sources.tsv.zip (Dec 7, 2026)
                $s['identical'] = strtolower((string) $f['checksum']) === "md5:" . (preg_match('/\.(zip|gz)$/', basename($f['key'])) ? $api->md5_of_zipped($s['master'], basename($f['key'])) : md5_file($s['master'])); // (Dec 11, 2026) also sources.tsv.gz
        }
    } catch(\Throwable $e) {}
    ob_end_clean();
    return $s;
}

function dataset_folders()
{   /* the TraitBank datasets' raw folders in TB_files/ (<concept_id>_<name>), not counting Terms and References.
       A server without them (none at all) can't run the reports that read the datasets, so those buttons aren't shown. */
    $skip = array('22776577', REF_CONCEPT_ID); // Terms, References
    $n = 0;
    foreach(glob(CONTENT_RESOURCE_LOCAL_PATH . "TB_files/*_*", GLOB_ONLYDIR) ?: array() as $d) {
        $b = basename($d);
        if(preg_match('/^(\d+)_/', $b, $m) && !in_array($m[1], $skip) && !str_ends_with($b, '_TraitBank')) $n++;
    }
    return $n;
}
function master_file()
{   // our local master: TB_files/22776838_Sources/input_files/sources.tsv, or null when this server has no copy yet
    $files = glob(CONTENT_RESOURCE_LOCAL_PATH . "TB_files/" . REF_CONCEPT_ID . "_*/input_files/sources.tsv");
    return $files ? $files[0] : null;
}
$n_datasets   = dataset_folders();
$has_master   = (bool) master_file();
$dataset_acts = array('datasets' => 'Check all datasets against Zenodo', 'processed' => 'Check all processed datasets', 'missing' => 'Check the unmappable list against the datasets (preview)', 'missing_apply' => 'Update the unmappable list');
$master_acts  = array('compare' => 'Compare our master with Zenodo', 'zenodo_changes' => 'Check Zenodo for changes (preview)', 'zenodo_changes_apply' => 'Check Zenodo for changes',
                      'duplicates' => 'List duplicate references', 'missing' => 'Check the unmappable list against the datasets (preview)', 'missing_apply' => 'Update the unmappable list');

$action = $_POST['action'] ?? '';
$out = '';
if(!$n_datasets && isset($dataset_acts[$action])) { // e.g. an old form posted again: these need the datasets
    $out .= "<p class='bad'>[" . h($dataset_acts[$action]) . "] needs the TraitBank datasets in TB_files/, and this server doesn't have them. Nothing was done.</p>";
    $action = '';
}
elseif(!$has_master && isset($master_acts[$action])) { // these need our local master
    $out .= "<p class='bad'>[" . h($master_acts[$action]) . "] needs our local master (sources.tsv), and this server doesn't have it yet. Click [Download Sources from Zenodo] first. Nothing was done.</p>";
    $action = '';
}
if($action == 'download_refs') {
    // = php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "only": "References"}'
    // Only when there's no local master yet: it never replaces one. Zenodo's latest sources.tsv (or references.tsv, its old name) becomes our master, and also the sync base
    // (the Zenodo version our master is in step with), so [Check Zenodo for changes] works from then on.
    if($has_master) $out .= "<p>Our master is already here. Nothing was downloaded. To see what's new on Zenodo, use [Check Zenodo for changes].</p>";
    else {
        set_time_limit(0);
        $cmd = "cd " . escapeshellarg(dirname(__FILE__) . "/../../update_resources/connectors") . " && " . escapeshellarg(PHP_BINDIR . "/php")
             . " generate_csv_new_model.php _ " . escapeshellarg('{"task": "refresh_all_TraitBank_datasets", "only": "References"}') . " 2>&1";
        $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", (string) shell_exec($cmd))));
        if($master = master_file()) {
            $rec = trim((string) @file_get_contents(CONTENT_RESOURCE_LOCAL_PATH . "TB_files/" . REF_CONCEPT_ID . ".record_id"));
            ob_start();
            try { $z = new ZenodoTraitBankAPI(); if(!$z->find_zenodo_base($master, 'sources.tsv')) $z->set_zenodo_base($master, 'sources.tsv', $master, $rec ? "record$rec" : date("Ymd_His")); }
            catch(\Throwable $e) { echo "\nERROR: " . $e->getMessage() . "\n"; }
            $log .= "\n" . trim(ob_get_clean());
            $has_master = true;
            $out .= "<p class='good'><b>Downloaded:</b> our master is now Zenodo's latest Sources" . ($rec ? " (record " . h($rec) . ")" : '') . ", "
                  . number_format(max(0, count(file($master, FILE_SKIP_EMPTY_LINES)) - 1)) . " references. The reports below can now be used.</p>";
        }
        else $out .= "<p class='bad'><b>The download didn't work:</b> there's still no local sources.tsv. See the log.</p>";
        $out .= log_box($log);
    }
    $action = '';
}
if($action == 'redownload') {
    // (Dec 17, 2026) [Re-download], under each command of [Check all datasets against Zenodo] and [Check all processed datasets]: runs exactly redownload_cmd(),
    // the command in the [Copy] box above it, in update_resources/connectors, as Terms Maintenance's [Download Terms file from Zenodo]. Then our copy's record is read again.
    set_time_limit(0);
    $cid    = preg_replace('/\D/', '', (string) ($_POST['concept_id'] ?? ''));
    $expect = preg_replace('/\D/', '', (string) ($_POST['expect'] ?? '')); // Zenodo's latest record when the button was shown
    $title  = $cid !== '' ? community_dataset($cid) : null;
    $rec    = fn() => trim((string) @file_get_contents(CONTENT_RESOURCE_LOCAL_PATH . "TB_files/$cid.record_id"));
    if($title === null) $out .= "<p class='bad'>Not a dataset of the TraitBank community that we download [" . h($cid) . "]. Run [Check all datasets against Zenodo] again. Nothing was downloaded.</p>";
    elseif($expect !== '' && $rec() === $expect) // e.g. the form posted again: the same version is never downloaded twice
        $out .= "<p class='good'><b>Already up to date:</b> our copy of " . h($title) . " is Zenodo's latest version (record " . h($expect) . "). Nothing was downloaded.</p>";
    else {
        $before = $rec();
        $cmd = "cd " . escapeshellarg(dirname(__FILE__) . "/../../update_resources/connectors") . " && "
             . preg_replace('/^php /', escapeshellarg(PHP_BINDIR . "/php") . " ", redownload_cmd($cid, $title)) . " 2>&1";
        $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", (string) shell_exec($cmd))));
        $after = $rec();
        if($after !== '' && ($expect === '' || $after === $expect))
            $out .= "<p class='good'><b>Downloaded:</b> our copy of " . h("$cid $title") . " is now Zenodo's latest version (record " . h($after) . ")"
                  . ($before !== '' && $before !== $after ? ", was record " . h($before) : '') . ". Then run its Jenkins job in <i>03 Generate TB Files</i>.</p>";
        else $out .= "<p class='bad'><b>The download didn't work:</b> our copy of " . h("$cid $title") . " is " . ($after === '' ? "still missing" : "still record " . h($after))
                  . ($expect !== '' ? " (Zenodo's latest is record " . h($expect) . ")" : '') . ". See the log, or run this command in the container, in <code>update_resources/connectors</code>:</p>"
                  . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(redownload_cmd($cid, $title)) . "</code></div>";
        $out .= log_box($log);
    }
    $action = '';
}
// ---------- reports: no password ----------
if($action == 'processed') {
    // = php generate_csv_new_model.php _ '{"task": "check_processed_TraitBank_datasets"}'
    set_time_limit(0);
    ob_start();
    try { $func = new $check_class(); $func->param = array('task' => 'check_processed_TraitBank_datasets'); $ret = $func->check_processed_TraitBank_datasets(); }
    catch(\Throwable $e) { $ret = false; echo "\nERROR: " . $e->getMessage() . "\n"; }
    $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", ob_get_clean())));
    if(!$ret) $out .= "<p class='bad'><b>The check could not run.</b> See the log.</p>";
    else {
        // (Dec 21, 2026) the Data Managers' loop: up to date (Zenodo's latest version is ours) / upload / process / not processed yet
        $n_ok = count($ret['up to date']); $todo = array_filter($ret['details'], fn($x) => $x['status'] != 'up to date');
        if(!$todo) $out .= "<p class='good'><b>All " . number_format($n_ok) . " datasets are up to date:</b> the latest version of each on Zenodo is our processed version.</p>";
        else {
            $out .= "<p class='bad'><b>" . count($todo) . " dataset(s) need attention</b> (" . number_format($n_ok) . " up to date):</p>"
                  . "<table border='1' cellpadding='4' cellspacing='0' style='font-size:13px'><tr><th>Dataset</th><th>Status</th><th>Latest on Zenodo</th><th>Our files made from</th><th>Why</th></tr>";
            foreach($todo as $label => $x) {
                $out .= "<tr><td>" . h($label) . "</td><td><b>" . h($x['status']) . "</b></td><td>" // (Dec 23, 2026) the record, a link to it on Zenodo
                      . "<a href='https://zenodo.org/records/" . rawurlencode((string) $x['latest']) . "' target='_blank'>" . h("record {$x['latest']}") . "</a>"
                      . "</td><td>" . h($x['stamp'] !== '' ? "record {$x['stamp']}" : '-') . ($x['processed_date'] ? "<br>" . h($x['processed_date']) : '') . "</td><td>" . h($x['why']) . "</td></tr>";
            }
            $out .= "</table>";
            if(array_filter($todo, fn($x) => in_array($x['status'], array('process', 'not processed yet'))))
                $out .= "<p><b>process / not processed yet:</b> run the dataset's Jenkins job in <i>03 Generate TB Files</i> (it downloads Zenodo's latest version, then builds the <code>_TraitBank</code> folder).</p>";
            $ups = array_filter($todo, fn($x) => $x['status'] == 'upload');
            if($ups) {
                $out .= "<p><b>upload:</b> run in the container, in <code>update_resources/connectors</code>. It makes a draft on Zenodo for review; "
                      . "then run the same command with <code>, \"publish\": 1</code> added before the last <code>}</code> (the draft is published, nothing is uploaded again).<br>"
                      . "Or click [Run task: upload_DMTraits_2Zenodo] under a command (the maintenance tools password): it runs that same command and makes the draft. Publishing stays on the command line.</p>";
                foreach($ups as $x) $out .= dm_upload_box($x);
            }
        }
        $out .= "<p><small>Up to date: the last \"auto uploaded by\" line of Zenodo's latest version is <code>TraitBank Maintenance</code>'s and names that same record.
                 \"Our files made from\": <code>TB_files/&lt;concept_id&gt;.processed_record_id</code>, written at the end of each job run. Times are server time.</small></p>";
    }
    $out .= log_box($log);
}
elseif($action == 'datasets') {
    // = php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "dry_run_YN": 1, "include_Terms_YN": 1, "include_References_YN": 1}'
    set_time_limit(0);
    ob_start();
    try { $func = new $check_class(); $func->param = array('task' => 'refresh_all_TraitBank_datasets', 'dry_run_YN' => 1, 'include_Terms_YN' => 1, 'include_References_YN' => 1);
          $ret = $func->refresh_all_TraitBank_datasets(); }
    catch(\Throwable $e) { $ret = false; echo "\nERROR: " . $e->getMessage() . "\n"; }
    $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", ob_get_clean())));
    if(!$ret) $out .= "<p class='bad'><b>The check could not run.</b> See the log.</p>";
    else {
        $n_ok = count($ret['up to date'] ?? array()); $n_out = count($ret['outdated'] ?? array());
        if(!$n_out) $out .= "<p class='good'><b>All " . number_format($n_ok) . " datasets are up to date:</b> our copies are Zenodo's latest versions (the TraitBank datasets, plus Terms and Sources).</p>";
        else {
            $out .= "<p class='bad'><b>" . number_format($n_out) . " dataset(s) out of date or missing</b> (" . number_format($n_ok) . " up to date):</p><pre>";
            preg_match_all('/^Outdated:\s+\[(\d+) (.*)\] \((.*)\)$/m', $log, $m, PREG_SET_ORDER);
            $items = array();
            foreach($m as $x) {
                $out .= h("$x[1] $x[2]: $x[3]") . "\n";
                $items[] = array($x[1], $x[2], preg_match("/Zenodo's latest is (\d+)/", $x[3], $z) ? $z[1] : ''); // (Dec 17, 2026) + a [Re-download] button each
            }
            $out .= "</pre>" . redownload_boxes($items);
            if(count($m) > 1) $out .= "<p>Or all of them in one go:</p>"
                . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h("php generate_csv_new_model.php _ '{\"task\": \"refresh_all_TraitBank_datasets\", \"include_Terms_YN\": 1, \"include_References_YN\": 1}'") . "</code></div>";
            $out .= ''
                  . (count($m) > 1 ? "<p><small>The last command downloads all the outdated ones in one go. Downloading Sources keeps our master; if Zenodo's copy has changes, use [Check Zenodo for changes].</small></p>"
                                   : "<p><small>Downloading Sources keeps our master; if Zenodo's copy has changes, use [Check Zenodo for changes].</small></p>");
        }
    }
    $out .= log_box($log);
}
elseif($action == 'compare') {
    [$ret, $log] = run_task(array('task' => 'compare_master_with_zenodo'));
    if(!$ret) $out .= "<p class='bad'><b>The comparison could not run.</b> See the log.</p>";
    elseif($ret['identical']) $out .= "<p class='good'><b>Identical:</b> our master is the same as Zenodo's latest version (record " . h($ret['zenodo_record']) . ").</p>";
    else $out .= "<p class='bad'><b>Different</b> from Zenodo's latest version (record " . h($ret['zenodo_record']) . "; ours: record " . h($ret['local_record'] ?: 'unknown') . ").</p>"
               . "<p>Only in our master: <b>" . number_format($ret['only_local']) . "</b> rows. Only on Zenodo: <b>" . number_format($ret['only_zenodo'])
               . "</b> rows. Different citation: <b>" . number_format($ret['different_citation']) . "</b> identifiers.</p>";
    $out .= files_in_log($log) . log_box($log);
}
elseif($action == 'missing') {
    [$ret, $log] = run_task(array('task' => 'sync_unmappable_identifiers_with_datasets', 'dry_run_YN' => 1));
    if($ret === false || $ret === null) {
        if(($i = strpos($log, "These local copies must be")) !== false) // our copy of a dataset is missing or older than Zenodo's latest
            $out .= "<p class='bad'><b>Not yet: some of our dataset copies are out of date.</b> Download them again first (from the command line), then run this again. Nothing was changed.</p>"
                  . "<pre>" . h(trim(substr($log, $i))) . "</pre>" . command_boxes(substr($log, $i));
        else $out .= "<p class='bad'><b>The preview could not run.</b> See the log.</p>";
    }
    else {
        $n = $ret['added'] + $ret['removed_in_master'] + $ret['removed_not_cited'];
        $out .= "<p><b>Preview</b> (nothing was changed): the unmappable list would get <b>" . number_format($ret['added']) . "</b> new ID(s) cited by the datasets;"
              . " <b>" . number_format($ret['removed_in_master']) . "</b> would be removed because they're now in the master, and <b>"
              . number_format($ret['removed_not_cited']) . "</b> because no dataset cites them any more.</p>";
        if(!$n) $out .= "<p class='good'><b>The unmappable list is already in step with the datasets and the master.</b> Nothing to update.</p>";
        else $out .= "<p>Do you want to update the unmappable list?</p>" . change_form('missing_apply', 'Update the unmappable list',
                     "Update the unmappable list now? (A backup is made first.)", array(),
                     "<label><input type='checkbox' name='crossref' value='1'> look up the new IDs in CrossRef first (those found go to the master)</label><br>");
        $out .= ids_table($ret['ids'] ?? array());
    }
    $out .= log_box($log);
}
elseif($action == 'zenodo_changes') {
    [$ret, $log] = run_task(array('task' => 'sync_zenodo_references', 'dry_run_YN' => 1));
    if(!$ret) $out .= "<p>No changes to take in from Zenodo (see the log). If Zenodo has a newer version, download it first (the log or the status above says how).</p>";
    else {
        $out .= "<p><b>Preview</b> (nothing was changed): Zenodo's copy would add <b>" . number_format((int) ($ret['added'] ?? 0)) . "</b> and remove <b>"
              . number_format((int) ($ret['removed'] ?? 0)) . "</b> row(s) in our master.</p>"
              . change_form('zenodo_changes_apply', "Take in Zenodo's changes", "Apply Zenodo's changes to our master now? (A backup is made first.)");
    }
    $out .= log_box($log);
}
elseif($action == 'duplicates') {
    [$ret, $log] = run_task(array('task' => 'utility_report_duplicate_identifiers_from_master'));
    if(!$ret) $out .= "<p class='bad'><b>The report could not run.</b> See the log.</p>";
    else {
        $n = max(0, count(file($ret, FILE_SKIP_EMPTY_LINES)) - 1);
        $out .= "<p><b>" . number_format($n) . "</b> row(s) in the duplicates report" . ($n ? '' : ": no identifier appears more than once") . ".</p>";
    }
    $out .= files_in_log($log) . log_box($log);
}
// ---------- changes: password + confirm ----------
elseif($action == 'missing_apply') {
    if(password_ok($out)) {
        [$ret, $log] = run_task(array('task' => 'sync_unmappable_identifiers_with_datasets', 'crossref_YN' => empty($_POST['crossref']) ? 0 : 1), 'missing_apply');
        if($ret === false || $ret === null) $out .= "<p class='bad'><b>The update could not run.</b> See the log.</p>";
        else $out .= "<p class='good'><b>Done:</b> " . number_format($ret['added']) . " ID(s) added to the unmappable list, " . number_format($ret['to_master'])
                   . " added to the master (CrossRef), " . number_format($ret['removed_in_master'] + $ret['removed_not_cited']) . " removed.</p>"
                   . ids_table($ret['ids'] ?? array());
        $out .= files_in_log($log) . saved_log_link($log) . log_box($log);
    }
}
elseif($action == 'zenodo_changes_apply') {
    if(password_ok($out)) {
        [$ret, $log] = run_task(array('task' => 'sync_zenodo_references'), 'zenodo_changes_apply');
        $out .= $ret ? "<p class='good'><b>Done:</b> Zenodo's changes were applied to our master.</p>" : "<p class='bad'><b>Nothing was applied.</b> See the log.</p>";
        $out .= files_in_log($log) . saved_log_link($log) . log_box($log);
    }
}
elseif($action == 'publish') {
    if(password_ok($out)) {
        [$ret, $log] = run_task(array('task' => 'upload_file_toZenodo', 'concept_id' => REF_CONCEPT_ID, 'publish' => 1), 'publish');
        if($ret && !empty($ret['published'])) $out .= "<p class='good'><b>Published: record " . h($ret['record_id']) . "</b> -- <a href='" . h($zenodo_url) . "' target='_blank'>see it on Zenodo</a></p>";
        else $out .= "<p class='bad'><b>Nothing was published.</b> See the log (e.g. Zenodo has changes we must take in first, or the file is identical)." . zenodo_failure($log) . "</p>";
        $out .= saved_log_link($log) . log_box($log, true);
    }
}
elseif($action == 'dm_draft') {
    // (Dec 21, 2026) [Run task: upload_DMTraits_2Zenodo], under each "upload" command of [Check all processed datasets]: runs exactly dm_upload_cmd()
    // (= that command) in update_resources/connectors. A draft only: never "publish" from this page. The task exits on any error, so it runs as a command, not in-process.
    $cid    = preg_replace('/\D/', '', (string) ($_POST['concept_id'] ?? ''));
    $source = preg_replace('/\D/', '', (string) ($_POST['source_record'] ?? ''));
    $folder = (string) ($_POST['folder'] ?? '');
    $title  = $cid !== '' ? community_dataset($cid) : null;
    if($title === null || $source === '' || !preg_match('/^' . $cid . '_[A-Za-z0-9_-]+_TraitBank$/', $folder))
        $out .= "<p class='bad'>Not a dataset that can be uploaded from here [" . h("$cid $folder") . "]. Run [Check all processed datasets] again. Nothing was uploaded.</p>";
    elseif(password_ok($out)) {
        set_time_limit(0);
        [$line, $json] = dm_upload_cmd($cid, $title, $folder, $source);
        $cmd = "cd " . escapeshellarg(dirname(__FILE__) . "/../../update_resources/connectors") . " && " . escapeshellarg(PHP_BINDIR . "/php")
             . " process_legacy_dwca.php _ " . escapeshellarg($json) . " 2>&1";
        $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", (string) shell_exec($cmd))));
        $out .= "<p>Ran: <code>" . h($line) . "</code></p>";
        [$pub_line] = dm_upload_cmd($cid, $title, $folder, $source, true);
        $pub_box = "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h($pub_line) . "</code></div>";
        if(preg_match('~(?:Draft ready for review, NOT published|already has these exact files, not published): (https://\S+)~', $log, $m))
            $out .= "<p class='good'><b>Draft made on Zenodo, not published:</b> " . h($title) . ", our processed files from record " . h($source)
                  . ". <a href='" . h($m[1]) . "' target='_blank'>Review the draft on Zenodo</a></p>"
                  . "<p>When it looks right, publish it (nothing is uploaded again; this can't be undone). Run in the container, in <code>update_resources/connectors</code>:</p>" . $pub_box;
        elseif(strpos($log, 'Nothing to do') !== false)
            $out .= "<p class='good'><b>Nothing to do:</b> the latest version of " . h($title) . " on Zenodo is our processed version already. Nothing was uploaded.</p>";
        elseif(preg_match('/The draft \d+ of an earlier run was published on Zenodo \(record (\d+)\)/', $log, $m))
            $out .= "<p class='good'><b>Already published:</b> the draft of an earlier run is record " . h($m[1]) . " on Zenodo; our local copy was updated. Nothing was uploaded.</p>";
        else $out .= "<p class='bad'><b>No draft was made.</b> See the log (the reason is near its end).</p>";
        $out .= log_box($log, true);
    }
}
// ---------- Data Manager files ----------
elseif($action == 'dm_upload') {
    $kind = $_POST['kind'] ?? '';
    $f = $_FILES['dm_file'] ?? null;
    $err = '';
    if(!isset($dm_kinds[$kind])) $err = "Please choose what kind of file it is.";
    elseif(!$f || $f['error'] !== UPLOAD_ERR_OK) $err = "No file was uploaded" . ($f && $f['error'] !== UPLOAD_ERR_NO_FILE ? " (upload error " . (int) $f['error'] . ")" : '') . ".";
    elseif(!preg_match('/\.tsv$/i', $f['name'])) $err = "The file must be a .tsv file (tab-separated). Got: [" . h($f['name']) . "]";
    elseif($f['size'] > $dm_max_mb * 1024 * 1024) $err = "The file is larger than $dm_max_mb MB. Use the command line instead (do_reference_mtce.php, the same task): it has no size limit.";
    else {
        $first = (string) fgets(fopen($f['tmp_name'], 'r'));
        $header = array_map('trim', explode("\t", rtrim(preg_replace('/^\xEF\xBB\xBF/', '', $first), "\r\n")));
        if(!in_array($header, $dm_kinds[$kind]['headers'], true))
            $err = "The file's header is [" . h(implode(", ", $header)) . "]. For \"" . h($dm_kinds[$kind]['label']) . "\" it must be: "
                 . implode(" -- or: ", array_map(fn($x) => "[" . implode(", ", $x) . "]", $dm_kinds[$kind]['headers']));
    }
    if($err) $out .= "<p class='bad'><b>The file was not accepted.</b> $err</p>";
    else {
        if(!is_dir($upload_dir)) @mkdir($upload_dir, 0777, true);
        $saved = $kind . "_" . date("Ymd_His") . ".tsv";
        if(!move_uploaded_file($f['tmp_name'], $upload_dir . $saved)) $out .= "<p class='bad'><b>The file could not be saved.</b></p>";
        else {
            $opts = array(); foreach($dm_kinds[$kind]['options'] as $k => $label) if(!empty($_POST[$k])) $opts[$k] = 1;
            [$ret, $log] = run_task(array_merge(array('task' => $dm_kinds[$kind]['task'], 'file' => $upload_dir . $saved, 'dry_run_YN' => 1), $opts));
            $out .= "<p>Received: [" . h($f['name']) . "], saved as [" . h($saved) . "]. Options: " . ($opts ? h(implode(", ", array_keys($opts))) : "none") . ".</p>";
            if(!$ret) $out .= "<p class='bad'><b>The preview could not run.</b> See the log.</p>";
            else {
                $out .= "<p><b>Preview</b> (nothing was changed): " . h(json_encode($ret)) . "</p>";
                $publish = empty($opts['no_upload_YN']);
                $out .= "<p>Do you want to apply this file" . ($publish ? " and publish the master on Zenodo" : " (no Zenodo upload yet)") . "?</p>"
                      . change_form('dm_apply', 'Apply' . ($publish ? ' and publish to Zenodo' : ''),
                          $publish ? "Apply this file to our master and PUBLISH the master on Zenodo?\n\nPublishing CANNOT be undone." : "Apply this file to our master now? (A backup is made first. No Zenodo upload.)",
                          array_merge(array('kind' => $kind, 'saved' => $saved), $opts));
            }
            $out .= log_box($log);
        }
    }
}
elseif($action == 'dm_apply') {
    $kind = $_POST['kind'] ?? ''; $saved = basename((string) ($_POST['saved'] ?? ''));
    if(!isset($dm_kinds[$kind]) || !preg_match('/^' . $kind . '_\d{8}_\d{6}\.tsv$/', $saved) || !is_file($upload_dir . $saved))
        $out .= "<p class='bad'>The uploaded file wasn't found. Please upload it again. Nothing was changed.</p>";
    elseif(password_ok($out)) {
        $opts = array(); foreach($dm_kinds[$kind]['options'] as $k => $label) if(!empty($_POST[$k])) $opts[$k] = 1;
        $param = array_merge(array('task' => $dm_kinds[$kind]['task'], 'file' => $upload_dir . $saved), $opts);
        if(empty($opts['no_upload_YN'])) $param['publish'] = 1;
        [$ret, $log] = run_task($param, 'dm_apply');
        $out .= "<p>File: [" . h($saved) . "]</p>";
        // (Dec 21, 2026) "Apply and publish": our master changed, but Zenodo didn't get it -> say so in red, not "Done" (on Dec 21 the
        // TreatmentBank citations were applied, the upload stopped at Zenodo, and the page said "Done")
        $changed = $ret && (($ret['added'] ?? 0) + ($ret['replaced'] ?? 0) + ($ret['deleted'] ?? 0)) > 0;
        $up = $ret['uploaded'] ?? false;
        if($changed && !empty($param['publish']) && !(is_array($up) && !empty($up['published'])))
            $out .= "<p class='bad'><b>Applied to our master, but NOT published on Zenodo:</b> " . h(json_encode($ret)) . zenodo_failure($log)
                  . "<br>Our master has the changes (a backup was made first). To publish it, use [Publish our master to Zenodo] above:"
                  . " it reuses a draft Zenodo may have left. Don't apply this file again.</p>";
        else $out .= $ret ? "<p class='good'><b>Done:</b> " . h(json_encode($ret)) . "</p>" : "<p class='bad'><b>Nothing was applied.</b> See the log.</p>";
        // (Dec 1, 2026) the result of her file, row by row, to send back to the Data Manager
        if(preg_match('/Result for the Data Manager \(([^)]*)\): \[[^\]]*\/(sources_22776838_dm_result_\d{8}_\d{6}\.tsv)\]/', $log, $m) && report_path($m[2]))
            $out .= "<p><b>Result for the Data Manager</b>: one row per row of her file, with what happened to it (" . h($m[1]) . "). "
                  . "<a class='button' href='main.php?download=" . rawurlencode($m[2]) . "'>Download</a> for the Data Manager<br>"
                  . "<small>" . h($m[2]) . ". Columns: identifier, citation (as in her file), result, note.</small></p>";
        $out .= files_in_log($log) . saved_log_link($log) . log_box($log, true);
    }
}

$st = status(); // after any change, so it shows the new state
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>References Maintenance</title>
<style>
    /* text links: one fixed color, visited or not (buttons keep their own colors) */
    a:not(.button), a:not(.button):visited { color: #0645ad; }
    body { font-family: Arial, sans-serif; }
    pre { background: #f4f4f4; padding: 10px; white-space: pre-wrap; word-break: break-all; font-size: 13px; text-align: left; }
    .bad { color: #b00000; } .good { color: #006400; }
    /* buttons: one shape; [Download] links and helper buttons ([Copy]) gray; form submissions blue, so "this runs something" stands apart */
    a.button, button, input[type=submit] { display: inline-flex; align-items: center; justify-content: center; box-sizing: border-box; height: 28px; padding: 0 12px;
        font: 14px Arial, sans-serif; vertical-align: middle; border: 1px solid #888; border-radius: 3px;
        background: #eee; color: #000; text-decoration: none; cursor: pointer; }
    a.button:hover, button:hover { background: #ddd; }
    input[type=submit], button[type=submit] { background: #2f6db5; color: #fff; border-color: #25578f; font-weight: bold; margin: 2px 0; }
    input[type=submit]:hover, button[type=submit]:hover { background: #25578f; }
    input[type=submit]:disabled, button[type=submit]:disabled { background: #e4e4e4; color: #888; border-color: #bbb; cursor: default; }
    td { text-align: left; vertical-align: top; }
    .wait { display: none; color: #008000; font-weight: bold; white-space: nowrap; } /* nowrap (Dec 4, 2026): the message stays on one line, never split */ form { margin: 6px 0; }
    /* "Working...": the three dots hop one after the other, like running steps */
    .dots { display: inline-block; }
    .dots span { display: inline-block; animation: hop 1.2s ease-in-out infinite; }
    .dots span:nth-child(2) { animation-delay: -1.0s; } /* negative (Dec 4, 2026): all 3 start at once, at the click; a positive delay never started in Chrome while the page waits for the server, so only dot 1 hopped */
    .dots span:nth-child(3) { animation-delay: -0.8s; } /* = 0.2s and 0.4s behind dot 1 in the 1.2s hop, as before */
    @keyframes hop { 0%, 60%, 100% { transform: translateY(0); opacity: 0.4; } 30% { transform: translateY(-5px); opacity: 1; } }
    @media (prefers-reduced-motion: reduce) { .dots span { animation: none; opacity: 1; } }
    table.status td { border: none; padding: 2px 10px 2px 0; }
    .cmd { margin: 4px 0; padding: 6px; background: #f4f4f4; border: 1px solid #ddd; font-size: 13px; word-break: break-all; }
    .cmd button { margin-right: 6px; }
    div.ids { max-height: 500px; overflow: auto; margin: 6px 0; } /* (Dec 8, 2026) the unmappable-list check: every ID with its datasets */
    table.ids { border-collapse: collapse; font-size: 13px; }
    table.ids th, table.ids td { border: 1px solid #ccc; padding: 3px 6px; }
    table.ids th { background: #eee; position: sticky; top: 0; }
    table.ids tr.change td:first-child { font-weight: bold; }
    table.ids td.id { word-break: break-all; max-width: 420px; }
    details.section > summary { cursor: pointer; } /* e.g. "Data Manager files": hidden until its title is clicked; a click again hides it */
</style>
<script>
function copyCmd(btn) {
    var text = btn.parentNode.querySelector('code').textContent;
    var done = function() { btn.textContent = 'Copied!'; setTimeout(function(){ btn.textContent = 'Copy'; }, 1500); };
    if(navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done); return; }
    var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select();
    try { document.execCommand('copy'); done(); } catch(e) {} document.body.removeChild(t);
}
</script>
<script>function busy(f) { f.querySelectorAll('input[type=submit]').forEach(function(b){ b.disabled = true; }); var w = f.querySelector('.wait'); if(w) w.style.display = 'inline'; return true; }</script>
</head>
<body>
<table border="1" cellpadding="15" cellspacing="1" align="center" width="75%">
    <tr><td style="text-align:center"><b>References Maintenance</b></td></tr>

    <tr><td>
        <small>All TraitBank datasets share one master list of references, published on <a href="<?php echo h($zenodo_url) ?>" target="_blank">Zenodo</a> (Sources, concept <?php echo REF_CONCEPT_ID ?>).
        This page keeps it complete and in step with Zenodo. <br><br>
        Reports change nothing. Changes need the maintenance tools password.<br><br>
        <span style="display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap">
            <span>Everything here can also be run from the command line (do_reference_mtce.php).</span>
            <span>See also: <a href="../full_reference_search/main.php">Full Reference Search</a> | <a href="<?php echo h($terms_page) ?>">Terms Maintenance</a>.</span></span></small>
    </td></tr>

    <tr><td><b>Status</b>
        <table class="status">
            <tr><td>Our master (sources.tsv):</td><td><?php echo $st['master'] ? "<b>" . number_format($st['rows']) . "</b> references, version record " . h($st['local_record'] ?: 'unknown') : "<span class='bad'>not found</span>" ?></td></tr>
            <tr><td>Zenodo's latest version:</td><td><?php echo $st['zenodo'] ? "record " . h($st['zenodo']['id']) : "<span class='bad'>could not be reached</span>" ?></td></tr>
            <tr><td>Our master vs Zenodo:</td><td><?php echo $st['identical'] === null ? '?' : ($st['identical'] ? "<span class='good'><b>identical</b></span>" : "<span class='bad'><b>different</b></span> (see [Compare our master with Zenodo])") ?></td></tr>
            <tr><td>Unmappable list:</td><td><?php echo $st['unmappable'] === null ? "<span class='bad'>not found</span>" : "<b>" . number_format($st['unmappable']) . "</b> ID(s) waiting for the Data Manager"
                . " <a class='button' href='main.php?download=unmappable_identifiers.tsv'>Download</a> (also on <a href='" . h($github_url) . "' target='_blank'>GitHub</a>)" ?></td></tr>
        </table>
    </td></tr>

    <tr><td><b>Reports</b> (change nothing)
        <form method="post" action="main.php" onsubmit="return busy(this);">
            <?php if($n_datasets): // these 3 read the TraitBank datasets in TB_files/ ?>
            <button type="submit" name="action" value="datasets">Check all datasets against Zenodo</button>
            <button type="submit" name="action" value="processed">Check all processed datasets</button>
            <?php endif; ?>
            <?php if($has_master): // these 4 need our local master (sources.tsv) ?>
            <button type="submit" name="action" value="compare">Compare our master with Zenodo</button>
            <?php if($n_datasets): ?>
            <button type="submit" name="action" value="missing">Check the unmappable list against the datasets (preview)</button>
            <?php endif; ?>
            <button type="submit" name="action" value="zenodo_changes">Check Zenodo for changes (preview)</button>
            <button type="submit" name="action" value="duplicates">List duplicate references</button>
            <?php else: ?>
            <button type="submit" name="action" value="download_refs">Download Sources from Zenodo</button>
            <?php endif; ?>
            <span class="wait"> This can take a few minutes. Working<span class="dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span></span>
        </form>
        <?php if($has_master): ?>
        <small><?php echo $n_datasets ? '"Check the unmappable list against the datasets" and "Check Zenodo for changes" show' : '"Check Zenodo for changes" shows' ?> a preview first; the button to apply it appears below the preview.</small>
        <?php else: ?>
        <small class="bad">This server doesn't have our master (sources.tsv) yet, so the reports that use it aren't shown: [Compare our master with Zenodo],
        <?php if($n_datasets) echo "[Check the unmappable list against the datasets], " ?>[Check Zenodo for changes] and [List duplicate references].
        [Download Sources from Zenodo] gets Zenodo's latest version as our master; they appear after that.</small>
        <?php endif; ?>
        <?php if(!$n_datasets) echo "<br><small class='bad'>This server doesn't have the TraitBank datasets (in TB_files/), so the reports that read them aren't shown: "
            . "[Check all datasets against Zenodo], [Check all processed datasets] and [Check the unmappable list against the datasets]. Run them where the datasets are.</small>"; ?>
    </td></tr>

    <tr><td><b>Publish our master to Zenodo</b> (can't be undone)<br>
        <?php if($st['identical']) echo "<p>The Zenodo file is already identical to our master. There's nothing to publish.</p><input type='submit' value='Publish our master to Zenodo' disabled title='The Zenodo file is already identical to our master'>";
              else echo change_form('publish', 'Publish our master to Zenodo', "Publish our master sources.tsv on Zenodo as a new version, gzipped as source.tsv.gz (the older sources.tsv.gz, sources.tsv.zip and sources.tsv are removed from the new version)?\n\nThis CANNOT be undone."); ?>
    </td></tr>

    <tr><td><details class="section"><summary><b>Data Manager files</b></summary>
        <form method="post" action="main.php" enctype="multipart/form-data" onsubmit="return busy(this);">
            <?php foreach($dm_kinds as $k => $kd) {
                echo "<label><input type='radio' name='kind' value='" . h($k) . "' required> <b>" . h($kd['label']) . "</b></label><br>";
                foreach($kd['options'] as $opt => $label) echo "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;<label><input type='checkbox' name='" . h($opt) . "' value='1' data-kind='" . h($k) . "'> " . h($label) . "</label><br>";
            } ?>
            <br>Browse File: <input type="file" name="dm_file" accept=".tsv" required> <small>(up to <?php echo $dm_max_mb ?> MB)</small>
            <input type="hidden" name="action" value="dm_upload">
            <input type="submit" value="Upload file and preview">
            <span class="wait"> Please wait. Working<span class="dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span></span>
        </form>
        <small>The preview changes nothing. To fix duplicates and corrected citations with one Zenodo upload: first "Rows to delete" with
        "don't upload to Zenodo yet" ticked, then "Citations to add" (which publishes both changes).</small>
    </details></td></tr>

    <?php if($out) echo "<tr><td><b>Result</b><br>$out</td></tr>"; ?>
</table>
<script>
// options apply to their own kind: untick the other kind's options when a kind is chosen
document.querySelectorAll("input[name=kind]").forEach(function(r){ r.addEventListener('change', function(){
    document.querySelectorAll("input[data-kind]").forEach(function(c){ c.disabled = (c.dataset.kind !== r.value); if(c.disabled) c.checked = false; }); }); });
</script>
</body></html>
