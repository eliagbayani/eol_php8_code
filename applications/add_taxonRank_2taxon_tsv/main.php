<?php
namespace php_active_record;
/* Add taxonRank to taxon.tsv: a web page for lib/connectors/AddTaxonRankAPI.php (Jan 2, 2027; the rule and why are described there)
   http://localhost:81/eol_php8_code/applications/add_taxonRank_2taxon_tsv/main.php
   - [Browse File] + [Add taxonRank]: reads a taxon.tsv (or taxon.tsv.gz), adds the taxonRank column and shows the counts
   - [Download taxon.tsv with taxonRank]: the new file, unzipped, named taxon.tsv
   It uploads nothing to Zenodo and changes none of our files, so no password. The uploaded file isn't kept (PHP removes it after the request);
   the newest KEEP_RESULTS new files are kept in CONTENT_RESOURCE_LOCAL_PATH/Add_taxonRank/.
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
ini_set('error_reporting', false);
ini_set('display_errors', false);
$GLOBALS['ENV_DEBUG'] = false;
require_library('connectors/AddTaxonRankAPI');

$work_dir  = CONTENT_RESOURCE_LOCAL_PATH . "Add_taxonRank/";
$result_re = '/^taxon_with_taxonRank_\d{8}_\d{6}_[0-9a-f]{8}\.tsv$/D'; // the only files [Download] serves
$max_mb    = getenv('MY_ENV') === 'development' ? 100 : 20; // as on the Full Reference Search page
const KEEP_RESULTS = 10;

if(isset($_GET['download'])) {
    $name = (string) $_GET['download'];
    if(!preg_match($result_re, $name) || !is_file($work_dir . $name)) { http_response_code(404); exit("Not found. Only the newest " . KEEP_RESULTS . " files are kept: please submit your taxon.tsv again."); }
    header('Content-Type: text/tab-separated-values; charset=utf-8');
    header('Content-Disposition: attachment; filename="taxon.tsv"');
    header('Content-Length: ' . filesize($work_dir . $name));
    while(ob_get_level()) ob_end_clean();
    readfile($work_dir . $name);
    exit;
}

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function names_list($title, $names, $total)
{   // a collapsed list of names, the first AddTaxonRankAPI::LIST_MAX
    if(!$total) return '';
    $out = "<details><summary><b>" . h($title) . "</b> (" . number_format($total) . ")</summary><ol>";
    foreach($names as $n) $out .= "<li>" . (trim($n) === '' ? "<i>(no scientificName)</i>" : h($n)) . "</li>";
    return $out . "</ol>" . ($total > count($names) ? "<p>... and " . number_format($total - count($names)) . " more (only the first " . count($names) . " are listed)</p>" : '') . "</details>";
}
function result_html($r, $upload_name, $file)
{
    $filled = 0; foreach($r['counts'] as $rank => $c) if($rank !== '') $filled += $c['with'] + $c['without'];
    $none = array_sum($r['counts']['']);
    $out = "<p class='good'><b>Done:</b> [" . h($upload_name) . "] has " . number_format($r['rows']) . " taxa. " . number_format($filled) . " got a taxonRank; " . number_format($none) . " got none.</p>";
    if($r['had_rank_column']) $out .= "<p>The file already has a taxonRank column: its " . number_format($r['kept']) . " ranks were kept, and only blank ones were filled.</p>";
    $key = $r['has_taxonKey'];
    $out .= "<table class='counts'><tr><th>taxonRank given</th>" . ($key ? "<th>Taxa without a taxonKey</th><th>Taxa with a taxonKey</th>" : '') . "<th>All</th></tr>";
    $sum = array('with' => 0, 'without' => 0);
    foreach($r['counts'] as $rank => $c) {
        $out .= "<tr><td>" . ($rank === '' ? "<i>none (left blank)</i>" : h($rank)) . "</td>" . ($key ? "<td class='n'>" . number_format($c['without']) . "</td><td class='n'>" . number_format($c['with']) . "</td>" : '')
              . "<td class='n'>" . number_format($c['with'] + $c['without']) . "</td></tr>";
        $sum['with'] += $c['with']; $sum['without'] += $c['without'];
    }
    $out .= "<tr><th>Total</th>" . ($key ? "<th class='n'>" . number_format($sum['without']) . "</th><th class='n'>" . number_format($sum['with']) . "</th>" : '') . "<th class='n'>" . number_format(array_sum($sum)) . "</th></tr></table>";
    if($r['short_rows']) $out .= "<p>" . number_format($r['short_rows']) . " row(s) have fewer columns than the header. Their missing columns were read as blank.</p>";
    $out .= names_list("Names with no rank", $r['lists'][''], $none);
    $out .= names_list("Names given \"infraspecific name\": please check them", $r['lists']['infraspecific name'], array_sum($r['counts']['infraspecific name']));
    return $out . "<p style='text-align:center'><a class='button main' href='main.php?download=" . rawurlencode($file) . "'>Download taxon.tsv with taxonRank</a></p>";
}

$out = '';
if($_SERVER['REQUEST_METHOD'] === 'POST') {
    set_time_limit(0);
    $f = $_FILES['taxon_file'] ?? null; $err = '';
    $too_large = "The file is larger than $max_mb MB." . " You can gzip it (taxon.tsv.gz) and submit that.";
    if(!$f) $err = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max_mb * 1024 * 1024 ? $too_large : "No file was received."; // over PHP's post_max_size, nothing arrives
    elseif(in_array($f['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) $err = $too_large;
    elseif($f['error'] !== UPLOAD_ERR_OK) $err = "No file was received" . ($f['error'] !== UPLOAD_ERR_NO_FILE ? " (error " . (int) $f['error'] . ")" : '') . ".";
    elseif(!preg_match('/\.(tsv|tab|txt)(\.gz)?$/i', $f['name'])) $err = "The file must be tab-separated: .tsv, .tab or .txt, or one of these gzipped (.gz).";
    elseif($f['size'] > $max_mb * 1024 * 1024) $err = $too_large;
    elseif(!is_dir($work_dir) && !@mkdir($work_dir, 0777, true) && !is_dir($work_dir)) $err = "The folder for the new file can't be made on the server.";
    else {
        $file = "taxon_with_taxonRank_" . date("Ymd_His") . "_" . bin2hex(random_bytes(4)) . ".tsv";
        try {
            $api = new AddTaxonRankAPI();
            $out = result_html($api->add_rank($f['tmp_name'], $work_dir . $file), $f['name'], $file);
            $old = array_values(array_filter(scandir($work_dir) ?: array(), fn($x) => preg_match($result_re, $x))); rsort($old, SORT_STRING); // the timestamp in the name: newest first
            foreach(array_slice($old, KEEP_RESULTS) as $x) @unlink($work_dir . $x);
        }
        catch(\Throwable $e) { $err = $e->getMessage(); }
    }
    if($err) $out = "<p class='bad'><b>The file" . (($f['name'] ?? '') !== '' ? " [" . h($f['name']) . "]" : '') . " was not processed, so there's nothing to download.</b><br>" . h($err) . "</p>";
}
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Add taxonRank to taxon.tsv</title>
<style>
    /* as on the Terms Maintenance page */
    a:not(.button), a:not(.button):visited { color: #0645ad; }
    body { font-family: Arial, sans-serif; }
    .bad { color: #b00000; } .good { color: #006400; }
    a.button, input[type=submit] { display: inline-flex; align-items: center; justify-content: center; box-sizing: border-box; height: 28px; padding: 0 12px;
        font: bold 14px Arial, sans-serif; vertical-align: middle; border: 1px solid #25578f; border-radius: 3px; background: #2f6db5; color: #fff; text-decoration: none; cursor: pointer; }
    a.button:hover, input[type=submit]:hover { background: #25578f; }
    input[type=submit]:disabled { background: #e4e4e4; color: #888; border-color: #bbb; cursor: default; }
    td { text-align: left; }
    table.counts { border-collapse: collapse; font-size: 14px; margin: 10px 0; } table.counts th, table.counts td { border: 1px solid #bbb; padding: 5px 10px; } table.counts .n { text-align: right; }
    details { margin: 8px 0; } details > summary { cursor: pointer; }
    .dots, .dots span { display: inline-block; }
    .dots span { animation: hop 1.2s ease-in-out infinite; }
    .dots span:nth-child(2) { animation-delay: -1.0s; }
    .dots span:nth-child(3) { animation-delay: -0.8s; }
    @keyframes hop { 0%, 60%, 100% { transform: translateY(0); opacity: 0.4; } 30% { transform: translateY(-5px); opacity: 1; } }
    @media (prefers-reduced-motion: reduce) { .dots span { animation: none; opacity: 1; } }
</style></head>
<body>
<table border="1" cellpadding="15" cellspacing="1" align="center" width="70%">
    <tr><td style="text-align:center"><b>Add taxonRank to taxon.tsv</b></td></tr>
    <tr><td><small>
        For a taxon file without ranks. Our taxon matching tries synonyms and spelling variants only for species and names below species, and it reads that from <b>taxonRank</b>.<br><br>
        Browse your <b>taxon.tsv</b> (or taxon.tsv.gz). It must have the column <b>scientificName</b>. The tool gives each taxon a rank from its name, without the authors
        (<a href="https://github.com/traitbank/ContentImport/issues/71#issuecomment-8191648605" target="_blank">the rule</a>):
        <ul>
            <li>two words, e.g. <i>Acacia karroo</i>: <b>species</b>;</li>
            <li>three words: <b>subspecies</b>, <b>variety</b> or <b>form</b>, as written in the name ("subsp.", "var.", "f."); if it isn't written, e.g. <i>Ursus arctos horribilis</i>: <b>infraspecific name</b>;</li>
            <li>anything else, e.g. a genus, a family or a name in capitals: no rank.</li>
        </ul>
        taxonRank is added as the last column. If the file already has it, its ranks are kept and only blank ones are filled. Nothing else in the file changes, and nothing is uploaded to Zenodo.<br><br>
        See also: <a href="../terms_maintenance/main.php">Terms Maintenance</a> | <?php if(getenv('MY_ENV') === 'development'): // the References page runs only on the Mac for now ?><a href="../reference_maintenance/main.php">References Maintenance</a> | <?php endif; ?><a href="../full_reference_search/main.php">Full Reference Search</a>
    </small></td></tr>
    <tr><td style="text-align:center">
        <form method="post" action="main.php" enctype="multipart/form-data" style="margin:0" onsubmit="this.querySelector('input[type=submit]').disabled = true; this.querySelector('span.wait').style.display = 'inline';">
            Browse File: <input type="file" name="taxon_file" accept=".tsv,.tab,.txt,.gz" required> <small>(up to <?php echo $max_mb ?> MB)</small>
            <input type="submit" value="Add taxonRank">
            <span class="wait" style="display:none; color:#008000; font-weight:bold"> Reading your file and adding taxonRank. This usually takes a few seconds<span class="dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span></span>
        </form>
    </td></tr>
    <?php if($out) echo "<tr><td>$out</td></tr>"; ?>
</table>
</body></html>
