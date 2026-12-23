<?php
namespace php_active_record;
/* Terms Maintenance: a web page for the Terms maintenance task (see update_resources/connectors/do_terms_mtce.php)
   http://localhost:81/eol_php8_code/applications/terms_maintenance/main.php
   - [Check Terms from Google Sheets] = php do_terms_mtce.php _ '{"task": "update_terms_from_googlesheet", "dry_run_YN": 1}'
       QC failed: the stats + [Download] the error report (Terms_file_errors_YYYY-MM-DD-HH-MM.tsv)
       QC passed: the stats + [Upload to Zenodo] (needs the password TERMS_MTCE_PASSWORD, defined in config/environments/<env>.php)
   - Available error reports: the reports kept in Terms_maintenance/ (newest first), each with [Download]
   - [Upload to Zenodo] = php do_terms_mtce.php _ '{"task": "update_terms_from_googlesheet", "publish": 1, "file": "<the checked sheet download>"}'
       i.e. exactly the sheet download that was checked is QC'd again and published -- CANNOT be undone.
   - [Download Terms file from Zenodo] (Dec 4, 2026; shown when our local copy in TB_files isn't Zenodo's latest) = exactly TermsMaintenanceAPI::download_command():
       php generate_csv_new_model.php _ '{"concept_id": "22776577", "redownload_zip_file_YN": 1, "task": "download_only", "what": "Main:Terms file"}'
       No password: it only downloads Zenodo's latest Terms into our local copy, and uploads nothing.
       (Dec 6, 2026) After a check, the local copy is also compared by content (our terms_1.0.tsv's md5 vs the md5 Zenodo gives).
       (Dec 24, 2026) Zenodo's file is term.tsv.gz from now on (gzipped; older versions: terms_1.0.tsv): compared by what it unzips to.
   - [Compare local terms to Zenodo] (Dec 6, 2026) = php do_terms_mtce.php _ '{"task": "compare_local_to_zenodo"}'
       Next to [Check ...] only in development (the Mac, MY_ENV); everywhere, it is offered after a check when our copy's content differs from Zenodo's.
       Equal (same record and same md5): says so. Not equal: downloads Zenodo's latest term.tsv.gz (or terms_1.0.tsv), unzipped, and overwrites our local file (old one kept as .bak_YYYY-MM-DD).
       No password: it only downloads from Zenodo, and uploads nothing.
   - [Apply Google Sheet to local copy] (Dec 19, 2026; offered after a check that passes and finds changes from Zenodo's latest)
       = php do_terms_mtce.php _ '{"task": "apply_googlesheet_to_local", "file": "<the checked sheet download>"}'
       For Sheet edits the Data Managers haven't published on Zenodo yet: the checked Sheet becomes our local Terms file (TB_files, used by the pipelines),
       the old one kept as .bak_YYYY-MM-DD; TB_files/22776577.from_googlesheet.json records it, so the page says "the Google Sheet of <date>"
       instead of "differs from Zenodo". When they publish a new version, the usual download replaces it. No password: it uploads nothing.
   - [Compare local DH to Zenodo] (Dec 22, 2026; its own section, the last row) = php generate_csv_new_model.php _ '{"task": "compare_local_DH_to_zenodo"}'
       (ZenodoTraitBankAPI::compare_local_DH_to_zenodo(), run in-process): is our TraitBank Reference Hierarchy file, the one match_taxa_2DH reads
       (DHConnLib_TB::DH_FILE), the file of Zenodo's latest version (concept 22776209)? By size and md5 (Zenodo's API gives them; ours computed).
       Downloads nothing and changes nothing. No password.
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
ini_set('error_reporting', false);
ini_set('display_errors', false);
$GLOBALS['ENV_DEBUG'] = false;
require_library('connectors/ZenodoTraitBankAPI');
require_library('connectors/GenerateTB_Files_Functions');
require_library('connectors/TermsMaintenanceAPI');
require_library('connectors/DHConnLib_TB'); // (Dec 22, 2026) DHConnLib_TB::DH_FILE, for [Compare local DH to Zenodo]

$work_dir    = CONTENT_RESOURCE_LOCAL_PATH . "Terms_maintenance/";
$sheet_url   = "https://docs.google.com/spreadsheets/d/" . TermsMaintenanceAPI::GOOGLE_SHEET_ID;
$zenodo_url  = "https://zenodo.org/records/22776577"; // the Terms concept: always resolves to the latest version
$report_re   = '/^Terms_file_errors_\d{4}-\d{2}-\d{2}-\d{2}-\d{2}\.tsv$/';
$sheet_re    = '/^terms_googlesheet_\d{8}_\d{6}\.tsv$/';
$api_class   = defined('TERMS_MTCE_TEST_CLASS') ? TERMS_MTCE_TEST_CLASS : __NAMESPACE__ . '\TermsMaintenanceAPI'; // tests only: a stand-in that never uploads
$has_password = defined('TERMS_MTCE_PASSWORD') && TERMS_MTCE_PASSWORD !== '';
$is_dev = getenv('MY_ENV') === 'development'; // (Dec 6, 2026) the top [Compare local terms to Zenodo] shows only here (the Mac): on eol-archive, an upload already
    // refreshes the local copy (refresh_local_copy()). After a check, the offer to compare/download when our copy isn't Zenodo's latest shows everywhere.

// [Download]: only an error report in Terms_maintenance/, nothing else
if(isset($_GET['download'])) {
    $name = (string) $_GET['download'];
    if(!preg_match($report_re, $name) || !is_file($work_dir . $name)) { http_response_code(404); exit("Not found"); }
    header('Content-Type: text/tab-separated-values; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($work_dir . $name));
    readfile($work_dir . $name);
    exit;
}

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function run_task($api_class, $param)
{   // runs the task in-process; returns array(result array or false, the printed output as plain text)
    set_time_limit(0);
    ob_start();
    try { $func = new $api_class($param); $ret = $func->start(); }
    catch(\Throwable $e) { $ret = false; echo "\nERROR: " . $e->getMessage() . "\n"; }
    $log = ob_get_clean();
    $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", $log))); // the library's few HTML line breaks
    return array($ret, $log);
}
function local_copy_note($ret)
{   // our local Terms copy in TB_files/ (used by the pipelines) vs Zenodo's latest (Nov 29, 2026). This page compares Google Sheets with
    // Zenodo; References Maintenance [Check all datasets against Zenodo] compares our local copy with Zenodo -- this line links the two.
    // (Dec 6, 2026) Also the content: our file's md5 vs the md5 Zenodo gives for its file, since the record ID alone (TB_files/22776577.record_id)
    // doesn't show a file edited by hand, or a download that didn't finish.
    $local = (string) ($ret['local_record'] ?? ''); $latest = (string) ($ret['zenodo_record'] ?? '');
    $local_md5 = (string) ($ret['local_md5'] ?? ''); $zenodo_md5 = (string) ($ret['zenodo_md5'] ?? '');
    if($latest === '') return '';
    $sheet = $ret['local_from_sheet'] ?? null; // (Dec 19, 2026) a Google Sheet applied locally
    if($sheet && $local === $latest)
        return "<p><small>Our local copy (TB_files, used by the pipelines) is " . sheet_note($sheet) . ". When the Data Managers publish a new version, the usual download replaces it."
             . " To put Zenodo's latest version back now instead: " . compare_button(true, true) . "</small></p>";
    if($local === $latest) {
        if($zenodo_md5 === '') return "<p><small>Our local copy (TB_files, used by the pipelines) is also Zenodo's latest version (record " . h($latest) . ").</small></p>";
        if($local_md5 === $zenodo_md5) return "<p><small>Our local copy (TB_files, used by the pipelines) is also Zenodo's latest version (record " . h($latest) . "), with the same content (md5 " . h($local_md5) . ").</small></p>";
        // same record, other content (or our file is missing): [Compare local terms to Zenodo] downloads it again and overwrites ours
        return "<p class='bad'><b>Our local copy (TB_files, used by the pipelines) says it is Zenodo's latest version (record " . h($latest) . "), but "
             . ($local_md5 === '' ? "our Terms file was not found" : "its content differs from Zenodo's file (md5 " . h($local_md5) . "; Zenodo's " . h($zenodo_md5) . ")") . ".</b>"
             . " To download it again, click [Copy], then paste it in the container, in <code>update_resources/connectors</code>:</p>"
             . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(TermsMaintenanceAPI::compare_command()) . "</code></div>"
             . "<div style='margin-top:6px'>OR you can click this button: " . compare_button(true) . "</div>";
    }
    return "<p class='bad'><b>Our local copy (TB_files, used by the pipelines) is " . ($local === '' ? "missing" : "record " . h($local)) . ($sheet ? " (with " . sheet_note($sheet) . ")" : '') . "; Zenodo's latest is record " . h($latest) . ".</b>"
         . " To download it, click [Copy], then paste it in the container, in <code>update_resources/connectors</code>:</p>"
         . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(TermsMaintenanceAPI::download_command()) . "</code></div>"
         . download_button($latest);
}
function sheet_note($m)
{   // (Dec 19, 2026) our local copy is a Google Sheet applied with [Apply Google Sheet to local copy] (TermsMaintenanceAPI::local_from_sheet()), '' if not
    if(!$m) return '';
    return "the Google Sheet as checked on " . h($m['applied']) . " ([" . h($m['sheet']) . "]), on top of Zenodo's record " . h($m['based_on_record'])
         . ": <b>" . h(TermsMaintenanceAPI::changes_count_text($m['changes'])) . " not on Zenodo yet</b>";
}
function local_sheet_marker($api_class)
{   // (Dec 19, 2026) for the top [Compare local terms to Zenodo]: is our local copy a Google Sheet applied locally? (the class prints its parameters: not shown)
    ob_start();
    try { $o = new $api_class(array('task' => '')); $m = $o->local_from_sheet(); } catch(\Throwable $e) { $m = null; }
    ob_end_clean();
    return $m;
}
function apply_button($ret)
{   // (Dec 19, 2026) [Apply Google Sheet to local copy]: after a check that passed and found changes from Zenodo's latest. Applies exactly the checked download.
    $c = $ret['changes'] ?? array();
    if(!empty($ret['local_from_sheet']) && ($ret['local_md5'] ?? '') !== '' && $ret['local_md5'] === ($ret['terms_md5'] ?? '') && ($ret['local_record'] ?? '') === ($ret['zenodo_record'] ?? ''))
        return "<p><b>Our local copy (TB_files, used by the pipelines) is already this Google Sheet</b> (" . h(TermsMaintenanceAPI::changes_count_text($c)) . " not on Zenodo yet).</p>";
    return "<form method='post' action='main.php' style='margin-top:10px' onsubmit=\"this.querySelector('input[type=submit]').disabled = true; this.querySelector('span.wait').style.display = 'inline';\">"
         . "Or, without uploading to Zenodo: use this Google Sheet as our local Terms file now (TB_files, used by the pipelines), e.g. while the Data Managers"
         . " haven't published these " . h(TermsMaintenanceAPI::changes_count_text($c)) . ". When they publish a new version, the usual download replaces it.<br>"
         . "<input type='hidden' name='action' value='apply_sheet'><input type='hidden' name='source' value='" . h(basename((string) $ret['source'])) . "'>"
         . "<input type='submit' value='Apply Google Sheet to local copy'>"
         . "<span class='wait' style='display:none; color:#008000; font-weight:bold'> Checking again and applying. This takes about a minute<span class='dots' aria-hidden='true'><span>.</span><span>.</span><span>.</span></span></span></form>";
}
function download_button($latest)
{   // (Dec 4, 2026) "OR you can click this button": runs the same command as the [Copy] box above (action download_terms); $latest = Zenodo's latest record, to confirm the download
    return "<form method='post' action='main.php' style='margin-top:6px' onsubmit=\"this.querySelector('input[type=submit]').disabled = true; this.querySelector('span').style.display = 'inline';\">"
         . "OR you can click this button: <input type='hidden' name='action' value='download_terms'><input type='hidden' name='expect' value='" . h($latest) . "'>"
         . "<input type='submit' value='Download Terms file from Zenodo'>"
         . "<span style='display:none; color:#008000; font-weight:bold'> Downloading from Zenodo. This can take a minute<span class='dots' aria-hidden='true'><span>.</span><span>.</span><span>.</span></span></span></form>";
}
function compare_button($inline = false, $from_sheet = false)
{   // (Dec 6, 2026) [Compare local terms to Zenodo] (action compare_local) = TermsMaintenanceAPI::compare_command(): equal -> says so; else downloads Zenodo's latest and overwrites ours
    // (Dec 19, 2026) $from_sheet: our copy is a Google Sheet applied locally, which this would replace: asks first
    $ask = $from_sheet ? "if(!confirm('Our local Terms file is the Google Sheet, with terms not on Zenodo yet.\\n\\nReplace it with Zenodo\\'s latest version?')) return false; " : '';
    return "<form method='post' action='main.php' style='" . ($inline ? "display:inline" : "margin-top:6px") . "' onsubmit=\"" . $ask . "this.querySelector('input[type=submit]').disabled = true; this.querySelector('span').style.display = 'inline';\">"
         . "<input type='hidden' name='action' value='compare_local'><input type='submit' value='Compare local terms to Zenodo'>"
         . "<span style='display:none; color:#008000; font-weight:bold; white-space:nowrap'> Comparing with Zenodo<span class='dots' aria-hidden='true'><span>.</span><span>.</span><span>.</span></span></span></form>";
}
function terms_local_record()
{   // the Zenodo record of our local Terms copy (TB_files/22776577.record_id, written by the download), '' if none
    $f = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/22776577.record_id";
    return is_file($f) ? trim((string) file_get_contents($f)) : '';
}
function changes_html($ret)
{   // (Dec 4, 2026) "Changes from Zenodo's latest": new, changed and removed terms (the Google Sheet vs Zenodo's latest Terms file), each
    // one listed (up to TermsMaintenanceAPI::CHANGE_EXAMPLES of each kind) (TermsMaintenanceAPI::changes_from_zenodo()). So a check shows that the Data Manager's edits were seen, before the upload.
    $c = $ret['changes'] ?? null;
    if(!$c) return '';
    $rec = h($ret['zenodo_record'] ?? '');
    $out = "<h4 style='margin-bottom:4px'>Changes from Zenodo's latest" . ($rec !== '' ? " (record $rec)" : '') . "</h4>";
    if(!$c['new'] && !$c['changed'] && !$c['removed']) return $out . "<p style='margin-top:0'>None: every term in Google Sheets is the same as on Zenodo.</p>";
    $out .= "<p style='margin-top:0'><b>" . number_format($c['new']) . " new, " . number_format($c['changed']) . " changed, " . number_format($c['removed']) . " removed</b> term(s)"
          . " (row = the row in Google Sheets).</p><ul style='margin-top:0'>";
    foreach(array('new' => 'New', 'changed' => 'Changed', 'removed' => 'Removed') as $kind => $label) {
        if(!$c[$kind]) continue;
        $out .= "<li><b>$label (" . number_format($c[$kind]) . ")</b><ol>"; // numbered: 1-7 new, 1-9 changed ...
        foreach($c['examples'][$kind] as $e) $out .= "<li>" . h(TermsMaintenanceAPI::change_text($e)) . "</li>";
        $out .= "</ol>";
        if($c[$kind] > count($c['examples'][$kind])) $out .= "<div>... and " . number_format($c[$kind] - count($c['examples'][$kind])) . " more (only the first " . number_format(TermsMaintenanceAPI::CHANGE_EXAMPLES) . " are listed)</div>";
        $out .= "</li>";
    }
    return $out . "</ul>";
}
const DH_COMPARE_COMMAND = 'php generate_csv_new_model.php _ \'{"task": "compare_local_DH_to_zenodo"}\''; // (Dec 22, 2026)
function run_dh_compare()
{   // (Dec 22, 2026) [Compare local DH to Zenodo] = DH_COMPARE_COMMAND, run in-process; returns array(result array or false, the printed output as plain text)
    set_time_limit(0);
    ob_start();
    try { $func = new ZenodoTraitBankAPI(); $func->param = array(); $ret = $func->compare_local_DH_to_zenodo(); }
    catch(\Throwable $e) { $ret = false; echo "\nERROR: " . $e->getMessage() . "\n"; }
    $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", ob_get_clean())));
    return array($ret, $log);
}
function dh_result_html($ret, $log)
{   // (Dec 22, 2026) the result of [Compare local DH to Zenodo]: the task's own "Result:" line (SAME / DIFFERENT and how),
    // then Zenodo's file(s) and ours side by side, the cells that differ from ours in red
    if(!$ret) return "<p class='bad'><b>The comparison couldn't be made.</b> Nothing was downloaded or changed. See the log, or run this command in the container, in <code>update_resources/connectors</code>:</p>"
                   . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(DH_COMPARE_COMMAND) . "</code></div>"
                   . "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
    $result = preg_match('/^Result: (.*)$/m', $log, $m) ? $m[1] : ($ret['same'] ? 'SAME.' : 'DIFFERENT.');
    $out = "<p class='" . ($ret['same'] ? 'good' : 'bad') . "'>" . preg_replace('/^(SAME content\.|SAME\.|DIFFERENT\.)/', '<b>$1</b>', h($result)) . "</p>";
    $url = "https://doi.org/10.5281/zenodo." . rawurlencode($ret['zenodo_record']);
    $ours = basename($ret['local_file']);
    $out .= "<table border='1' cellpadding='6' style='border-collapse:collapse; font-size:13px'>"
          . "<tr><th></th><th>File</th><th>Size (bytes)</th><th>md5</th><th>Date</th></tr>";
    $unz = $ret['zenodo_unzipped_files'] ?? array(); // (Dec 24, 2026) a .gz (e.g. hierarchy.tsv.gz): compared by what it unzips to, shown in its own row
    foreach($ret['zenodo_files'] as $name => $z) {
        $cmp = !isset($unz[$name]) && ($name === $ours || $name === $ret['zenodo_file']); // the Zenodo file compared with ours
        $bad = function($differs) use ($cmp) { return $cmp && $differs ? " class='diff'" : ''; };
        $out .= "<tr><td>Zenodo's latest (<a href='" . h($url) . "' target='_blank'>record " . h($ret['zenodo_record']) . "</a>)</td><td" . $bad($name !== $ours) . ">" . h($name) . "</td>"
              . "<td" . $bad($z['size'] !== $ret['local_size']) . " style='text-align:right'>" . number_format($z['size']) . "</td>"
              . "<td" . $bad($z['md5'] !== $ret['local_md5']) . "><code>" . h($z['md5']) . "</code></td><td>published " . h($ret['zenodo_published']) . "</td></tr>";
        if(isset($unz[$name])) { $u = $unz[$name]; $d = fn($differs) => $differs ? " class='diff'" : '';
            $out .= "<tr><td>Zenodo's [" . h($name) . "] unzipped (streamed, not saved)</td><td>" . h(preg_replace('/\.gz$/i', '', $name)) . "</td>"
                  . "<td" . $d($u['size'] !== $ret['local_size']) . " style='text-align:right'>" . number_format($u['size']) . "</td>"
                  . "<td" . $d($u['md5'] !== $ret['local_md5']) . "><code>" . h($u['md5']) . "</code></td><td></td></tr>"; }
    }
    $out .= "<tr><td>Ours (local)</td><td>" . h($ours) . "</td><td style='text-align:right'>" . number_format($ret['local_size']) . "</td>"
          . "<td><code>" . h($ret['local_md5']) . "</code></td><td>modified " . h($ret['local_modified']) . "</td></tr></table>";
    $out .= "<p><small>Zenodo's latest version: <a href='" . h($url) . "' target='_blank'>" . h($ret['zenodo_title']) . "</a>. Our file: <code>" . h($ret['local_file']) . "</code>."
          . ($unz ? " A gzipped file was streamed to compare what it unzips to; nothing was saved or changed: this button only compares.</small></p>"
                  : " Nothing was downloaded or changed: this button only compares.</small></p>");
    return $out . "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
}
function part($log, $from, $to = null)
{   // the text of $log from the line starting with $from, up to (not including) the line starting with $to
    $i = strpos("\n$log", "\n$from"); if($i === false) return '';
    $s = substr($log, $i);
    if($to !== null && ($j = strpos($s, "\n$to")) !== false) $s = substr($s, 0, $j);
    return trim($s);
}

$action = $_POST['action'] ?? '';
$out = ''; // the result HTML
$dh_out = ''; // (Dec 22, 2026) the result of [Compare local DH to Zenodo], shown in its own section (the last row)
if($action == 'compare_dh') {
    [$dh_ret, $dh_log] = run_dh_compare();
    $dh_out = dh_result_html($dh_ret, $dh_log);
}
elseif($action == 'check') {
    [$ret, $log] = run_task($api_class, array('task' => 'update_terms_from_googlesheet', 'dry_run_YN' => 1));
    if(!$ret) $out .= "<p class='bad'><b>The check could not run.</b> See the log below.</p>";
    else {
        $out .= changes_html($ret); // (Dec 4, 2026) what changed in the sheet since Zenodo's latest version
        $out .= "<pre>" . h(part($log, "QC:", "QC ")) . "</pre>";
        if($ret['errors']) {
            $name = basename((string) $ret['report']);
            $out .= "<p>Once you've fixed the error(s) in Google Sheets, you can click button [Check Terms from Google Sheets] again.</p>";
            $out .= "<p class='bad'><b>QC failed: " . number_format($ret['errors']) . " error(s).</b> Report: [" . h($name) . "] "
                  . "<a class='button' href='main.php?download=" . rawurlencode($name) . "'>Download</a><br>Nothing was uploaded.</p>";
        }
        else {
            $out .= "<p class='good'><b>There are no errors</b>" . ($ret['warnings'] ? " (" . number_format($ret['warnings']) . " warning(s): name+type duplicates already on Zenodo)" : "") . ".</p>";
            if(!empty($ret['identical_to_zenodo'])) {
                $out .= "<p><b>The Zenodo file is already identical to the Google Sheets file.</b> There's nothing to upload. "
                      . "<a href='" . h($zenodo_url) . "' target='_blank'>See it on Zenodo</a></p>"
                      . "<input type='submit' value='Upload to Zenodo' disabled title='The Zenodo file is already identical to the Google Sheets file'>";
            }
            elseif(!$has_password) $out .= "<p class='bad'>Uploading is disabled: TERMS_MTCE_PASSWORD isn't set in config/environments/" . h($GLOBALS['ENV_NAME'] ?? '') . ".php</p>";
            else {
                $out .= "<form method='post' action='main.php' onsubmit=\"return confirm('Publish this Terms file to Zenodo?\\n\\nThis creates a new published version and CANNOT be undone.');\">"
                      . "Do you want to proceed uploading this Terms file to Zenodo: "
                      . "<input type='hidden' name='action' value='upload'>"
                      . "<input type='hidden' name='source' value='" . h(basename((string) $ret['source'])) . "'>"
                      . "<input type='password' name='password' placeholder='password' required autocomplete='off'> "
                      . "<input type='submit' value='Upload to Zenodo'></form>";
            }
            if(empty($ret['identical_to_zenodo'])) $out .= apply_button($ret); // (Dec 19, 2026)
            $out .= local_copy_note($ret);
        }
    }
    $out .= "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
}
elseif($action == 'apply_sheet') {
    // (Dec 19, 2026) [Apply Google Sheet to local copy] = php do_terms_mtce.php _ '{"task": "apply_googlesheet_to_local", "file": "<the checked sheet download>"}'
    $source = basename((string) ($_POST['source'] ?? ''));
    if(!preg_match($sheet_re, $source) || !is_file($work_dir . $source)) $out .= "<p class='bad'>The checked file [" . h($source) . "] wasn't found. Please run the check again. Our local copy was not changed.</p>";
    else {
        [$ret, $log] = run_task($api_class, array('task' => 'apply_googlesheet_to_local', 'file' => $work_dir . $source));
        if(!$ret) $out .= "<p class='bad'><b>It didn't work.</b> Our local copy was not changed, unless the log says otherwise. See the log, or run this command in the container, in <code>update_resources/connectors</code>:</p>"
                        . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(TermsMaintenanceAPI::apply_command($work_dir . $source)) . "</code></div>";
        elseif($ret['errors']) $out .= "<p class='bad'><b>QC failed: " . number_format($ret['errors']) . " error(s).</b> Our local copy was not changed. Please run the check again.</p>";
        elseif(!empty($ret['identical_to_zenodo'])) $out .= "<p><b>The Google Sheet is identical to Zenodo's latest version</b> (record " . h($ret['zenodo_record']) . "): there's nothing to apply. Our local copy was not changed.</p>" . local_copy_note($ret);
        elseif($ret['applied'] === 'already') $out .= "<p class='good'><b>Already applied:</b> our local copy (TB_files, used by the pipelines) is already this Google Sheet. Nothing was changed.</p>";
        else {
            $out .= "<p class='good'><b>Applied:</b> our local Terms file (TB_files, used by the pipelines) is now " . sheet_note($ret['local_from_sheet']) . "."
                  . ($ret['backup'] !== '' ? " The old one is kept as [" . h(basename($ret['backup'])) . "]." : '') . " Nothing was uploaded to Zenodo.</p>"
                  . "<p><small>When the Data Managers publish a new version on Zenodo, the usual download ([Download Terms file from Zenodo]) replaces it.</small></p>";
            $out .= changes_html($ret);
        }
    }
    if(isset($log)) $out .= "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
}
elseif($action == 'download_terms') {
    // (Dec 4, 2026) [Download Terms file from Zenodo]: exactly TermsMaintenanceAPI::download_command() (the [Copy] command), run in update_resources/connectors,
    // as References Maintenance's [Download Sources from Zenodo]. Then our local copy's record is read again to say whether it worked.
    set_time_limit(0);
    $expect = preg_replace('/\D/', '', (string) ($_POST['expect'] ?? '')); // Zenodo's latest record when the button was shown
    $before = terms_local_record();
    $cmd = "cd " . escapeshellarg(dirname(__FILE__) . "/../../update_resources/connectors") . " && "
         . preg_replace('/^php /', escapeshellarg(PHP_BINDIR . "/php") . " ", TermsMaintenanceAPI::download_command()) . " 2>&1";
    $log = trim(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), "\n", (string) shell_exec($cmd))));
    $after = terms_local_record();
    if($after !== '' && $after === $before && ($expect === '' || $after === $expect)) // e.g. the form posted again: the same version is never downloaded twice
        $out .= "<p class='good'><b>Already up to date:</b> our local copy (TB_files, used by the pipelines) is Zenodo's latest version (record " . h($after) . "). Nothing was downloaded.</p>";
    elseif($after !== '' && ($expect === '' || $after === $expect))
        $out .= "<p class='good'><b>Downloaded:</b> our local copy (TB_files, used by the pipelines) is now Zenodo's latest version (record " . h($after) . ")"
              . ($before !== '' && $before !== $after ? ", was record " . h($before) : '') . ".</p>";
    else $out .= "<p class='bad'><b>The download didn't work:</b> our local copy is " . ($after === '' ? "still missing" : "still record " . h($after))
              . ($expect !== '' ? " (Zenodo's latest is record " . h($expect) . ")" : '') . ". See the log, or run this command in the container, in <code>update_resources/connectors</code>:</p>"
              . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(TermsMaintenanceAPI::download_command()) . "</code></div>";
    $out .= "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
}
elseif($action == 'compare_local') {
    // (Dec 6, 2026) [Compare local terms to Zenodo] = php do_terms_mtce.php _ '{"task": "compare_local_to_zenodo"}' (TermsMaintenanceAPI::compare_command())
    [$ret, $log] = run_task($api_class, array('task' => 'compare_local_to_zenodo'));
    if($ret && $ret['equal'])
        $out .= "<p class='good'><b>Equal:</b> our local Terms file (TB_files, used by the pipelines) is Zenodo's latest version (record " . h($ret['zenodo_record'])
              . "), with the same content (md5 " . h($ret['zenodo_md5']) . "). Nothing was downloaded.</p>";
    elseif($ret && $ret['downloaded']) {
        $was = array();
        $was[] = $ret['local_record_before'] === '' ? "no record ID" : "record " . h($ret['local_record_before']);
        $was[] = $ret['local_md5_before'] === '' ? "no Terms file" : "md5 " . h($ret['local_md5_before']);
        $out .= "<p class='good'><b>Not equal</b> (ours was " . implode(", ", $was) . "): <b>downloaded Zenodo's latest version</b> (record " . h($ret['zenodo_record'])
              . ", md5 " . h($ret['zenodo_md5']) . ") and overwrote our local Terms file (TB_files, used by the pipelines)."
              . ($ret['backup'] !== '' ? " The old one is kept as [" . h(basename($ret['backup'])) . "]." : '')
              . (!empty($ret['from_sheet_before']) ? " It was the Google Sheet applied on " . h($ret['from_sheet_before']['applied']) . " (" . h(TermsMaintenanceAPI::changes_count_text($ret['from_sheet_before']['changes'])) . " not on Zenodo)." : '') . "</p>";
    }
    else $out .= "<p class='bad'><b>The comparison or the download didn't work.</b> Our local copy was not changed, unless the log says otherwise. See the log, or run this command in the container, in <code>update_resources/connectors</code>:</p>"
              . "<div class='cmd'><button type='button' onclick='copyCmd(this)'>Copy</button> <code>" . h(TermsMaintenanceAPI::compare_command()) . "</code></div>";
    $out .= "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
}
elseif($action == 'upload') {
    $source = basename((string) ($_POST['source'] ?? ''));
    if(!$has_password)                                                 $out .= "<p class='bad'>Uploading is disabled: TERMS_MTCE_PASSWORD isn't set. Nothing was uploaded.</p>";
    elseif(!hash_equals(TERMS_MTCE_PASSWORD, (string) ($_POST['password'] ?? ''))) $out .= "<p class='bad'>Wrong password. Nothing was uploaded.</p>";
    elseif(!preg_match($sheet_re, $source) || !is_file($work_dir . $source)) $out .= "<p class='bad'>The checked file [" . h($source) . "] wasn't found. Please run the check again. Nothing was uploaded.</p>";
    else {
        [$ret, $log] = run_task($api_class, array('task' => 'update_terms_from_googlesheet', 'publish' => 1, 'file' => $work_dir . $source));
        $out .= "<p>Uploaded file: the Google Sheets as checked, [" . h($source) . "]</p>";
        if(!$ret) $out .= "<p class='bad'><b>The upload could not run.</b> See the log below.</p>";
        elseif($ret['errors']) $out .= "<p class='bad'><b>QC failed: " . number_format($ret['errors']) . " error(s).</b> Nothing was uploaded. Please run the check again.</p>";
        elseif($ret['uploaded']) $out .= "<p class='good'><b>Done: " . h($ret['uploaded']) . "</b> -- <a href='" . h($zenodo_url) . "' target='_blank'>see it on Zenodo</a></p>" . local_copy_note($ret);
        else $out .= "<p class='bad'><b>Nothing was uploaded.</b></p>";
        $out .= "<pre>" . h(part($log, "QC passed", "Result:") ?: part($log, "QC:", "Result:")) . "</pre>";
        $out .= "<details><summary>Full log</summary><pre>" . h($log) . "</pre></details>";
    }
}
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Terms Maintenance</title>
<style>
    /* text links: one fixed color, visited or not (buttons keep their own colors) */
    a:not(.button), a:not(.button):visited { color: #0645ad; }
    body { font-family: Arial, sans-serif; }
    pre { background: #f4f4f4; padding: 10px; white-space: pre-wrap; word-break: break-all; font-size: 13px; text-align: left; }
    .bad { color: #b00000; } .good { color: #006400; }
    td.diff { color: #b00000; font-weight: bold; } /* [Compare local DH to Zenodo]: a Zenodo value that differs from ours */
    /* buttons: one shape; [Download] links gray; form submissions blue, so "this runs something" stands apart */
    a.button, button, input[type=submit] { display: inline-flex; align-items: center; justify-content: center; box-sizing: border-box; height: 28px; padding: 0 12px;
        font: 14px Arial, sans-serif; vertical-align: middle; border: 1px solid #888; border-radius: 3px;
        background: #eee; color: #000; text-decoration: none; cursor: pointer; }
    a.button:hover, button:hover { background: #ddd; }
    input[type=submit], button[type=submit] { background: #2f6db5; color: #fff; border-color: #25578f; font-weight: bold; margin: 2px 0; }
    input[type=submit]:hover, button[type=submit]:hover { background: #25578f; }
    input[type=submit]:disabled, button[type=submit]:disabled { background: #e4e4e4; color: #888; border-color: #bbb; cursor: default; }
    td { text-align: left; }
    /* "Checking...": the three dots hop one after the other, like on the other maintenance pages */
    .dots { display: inline-block; }
    .dots span { display: inline-block; animation: hop 1.2s ease-in-out infinite; }
    .dots span:nth-child(2) { animation-delay: -1.0s; } /* negative (Dec 4, 2026): all 3 start at once, at the click; a positive delay never started in Chrome while the page waits for the server, so only dot 1 hopped */
    .dots span:nth-child(3) { animation-delay: -0.8s; } /* = 0.2s and 0.4s behind dot 1 in the 1.2s hop, as before */
    @keyframes hop { 0%, 60%, 100% { transform: translateY(0); opacity: 0.4; } 30% { transform: translateY(-5px); opacity: 1; } }
    @media (prefers-reduced-motion: reduce) { .dots span { animation: none; opacity: 1; } }
    /* a command with a [Copy] button, as on the References Maintenance page */
    .cmd { margin: 4px 0; padding: 6px; background: #f4f4f4; border: 1px solid #ddd; font-size: 13px; word-break: break-all; text-align: left; }
    .cmd button { margin-right: 6px; }
    details.reports > summary { cursor: pointer; } /* "Available error reports": hidden until its title is clicked; a click again hides it */
</style>
<script>
function copyCmd(btn) { // copies the command next to the button; the fallback works on http://localhost too
    var text = btn.parentNode.querySelector('code').textContent;
    var done = function() { btn.textContent = 'Copied!'; setTimeout(function(){ btn.textContent = 'Copy'; }, 1500); };
    if(navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done); return; }
    var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select();
    try { document.execCommand('copy'); done(); } catch(e) {} document.body.removeChild(t);
}
</script></head>
<body>
<table border="1" cellpadding="15" cellspacing="1" align="center" width="70%">
    <tr align="center"><td style="text-align:center"><b>Terms Maintenance</td></tr>
<tr align="center"><td>
        <small>The master TraitBank Terms file is in <a href="<?php echo h($sheet_url) ?>" target="_blank">Google Sheets</a>, edited by the data managers.<br><br>
        The button below <b>[Check Terms from Google Sheets]</b>, downloads the file from Google Sheets, builds the Terms file and runs the quality checks (QC). It never uploads anything.<br><br>
        If there are errors, download the report: each problem has its row number in the Google Sheets.<br><br>
        If there are none but the Data Managers haven't published the changes on Zenodo yet, <b>[Apply Google Sheet to local copy]</b> (after the check) makes the Google Sheet our local Terms file (TB_files, used by the pipelines) now. It uploads nothing.<br><br>
        <?php if($is_dev): ?>The button <b>[Compare local terms to Zenodo]</b> compares our local Terms file (TB_files, used by the pipelines) with Zenodo's latest version: if they are equal, it says so; if not, it downloads Zenodo's latest and overwrites our local file (the old one is kept as a .bak).<br><br><?php endif; ?>
        <span style="display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap">
            <span>If there are none, you can publish the file on <a href="<?php echo h($zenodo_url) ?>" target="_blank">Zenodo</a> (Terms, concept 22776577).</span>
            <span>See also: <?php if(getenv('MY_ENV') === 'development'): // the References page runs only on the Mac for now ?><a href="../reference_maintenance/main.php">References Maintenance</a> | <?php endif; ?><a href="../full_reference_search/main.php">Full Reference Search</a>.</span></span>
    </small>
    </td></tr>
    <tr><td style="text-align:center">
        <!-- (Dec 6, 2026) the 2 buttons in one row, side by side (each one's "working" message shows next to it) -->
        <div style="display:flex; justify-content:center; align-items:center; gap:24px; flex-wrap:wrap">
        <form method="post" action="main.php" style="margin:0" onsubmit="this.querySelector('input[type=submit]').disabled = true; this.querySelector('span').style.display = 'inline';">
            <input type="hidden" name="action" value="check">
            <input type="submit" value="Check Terms from Google Sheets">
            <span style="display:none; color:#008000; font-weight:bold"> This takes about a minute. Checking<span class="dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span></span>
        </form>
        <?php if($is_dev) echo compare_button(true, local_sheet_marker($api_class) !== null); // (Dec 6, 2026) development (the Mac) only: see $is_dev; (Dec 19, 2026) asks first if our copy is a Google Sheet ?>
        </div>
    </td></tr>
    <?php if($out) echo "<tr><td>$out</td></tr>"; ?>
    <tr><td>
        <?php
        $reports = is_dir($work_dir) ? array_values(array_filter(scandir($work_dir) ?: array(), fn($f) => preg_match($report_re, $f) && is_file($work_dir . $f))) : array();
        rsort($reports, SORT_STRING); // the timestamp in the name: newest first
        ?>
        <details class="reports"><summary><b>Available error reports</b> <small>(newest first; only the newest <?php echo TermsMaintenanceAPI::KEEP_REPORTS ?> are kept) (<?php echo count($reports) ?>)</small></summary>
        <?php
        if(!$reports) echo "<p>There are no error reports.</p>";
        else {
            echo "<table cellpadding='4' style='margin-top:8px'>";
            foreach($reports as $f) {
                preg_match('/(\d{4})-(\d{2})-(\d{2})-(\d{2})-(\d{2})/', $f, $m);
                echo "<tr><td>" . h($f) . "</td><td>$m[1]-$m[2]-$m[3] $m[4]:$m[5]</td><td>" . number_format(filesize($work_dir . $f) / 1024) . " KB</td>"
                   . "<td><a class='button' href='main.php?download=" . rawurlencode($f) . "'>Download</a></td></tr>";
            }
            echo "</table>";
        }
        ?>
        </details>
    </td></tr>
    <!-- (Dec 22, 2026) a section of its own: the TraitBank Reference Hierarchy (DH), not the Terms -->
    <tr id="dh"><td>
        <div style="text-align:center"><b>TraitBank Reference Hierarchy</b></div><br>
        <small>The button <b>[Compare local DH to Zenodo]</b> compares our local hierarchy file, the one the pipelines' taxon matching reads (match_taxa_2DH:
        <code><?php echo h(DHConnLib_TB::DH_FILE) ?></code>), with the file of Zenodo's latest version
        (<a href="https://zenodo.org/records/22776209" target="_blank">TraitBank Reference Hierarchy</a>, concept 22776209), by size and md5.
        A gzipped file there (e.g. hierarchy.tsv.gz) is streamed and unzipped in memory, never saved, and compared by what it unzips to.
        It downloads nothing and changes nothing.</small><br><br>
        <div style="text-align:center">
        <form method="post" action="main.php#dh" style="margin:0" onsubmit="this.querySelector('input[type=submit]').disabled = true; this.querySelector('span').style.display = 'inline';">
            <input type="hidden" name="action" value="compare_dh">
            <input type="submit" value="Compare local DH to Zenodo">
            <span style="display:none; color:#008000; font-weight:bold"> Comparing with Zenodo. This takes about 15 seconds<span class="dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span></span>
        </form>
        </div>
        <?php echo $dh_out; ?>
    </td></tr>
</table>
</body></html>
