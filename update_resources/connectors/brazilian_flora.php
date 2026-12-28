<?php
namespace php_active_record;
/* 
wget -c "https://ipt.jbrj.gov.br/jbrj/archive.do?r=lista_especies_flora_brasil" -O /extra/other_files/GBIF_DwCA/lista_especies_flora_brasil.zip

BF	Wednesday 2019-10-09 10:48:30 AM{"measurement_or_fact_specific.tab":407771,"occurrence_specific.tab":407771,"reference.tab":55234,"taxon.tab":122658,"vernacular_name.tab":9124,"time_elapsed":{"sec":923.5,"min":15.39,"hr":0.26}} Mac Mini
BF	Wednesday 2019-10-09 10:46:32 AM{"measurement_or_fact_specific.tab":407771,"occurrence_specific.tab":407771,"reference.tab":55234,"taxon.tab":122658,"vernacular_name.tab":9124,"time_elapsed":{"sec":466.44,"min":7.77,"hr":0.13}} eol-archive
BF	Thursday 2019-10-10 05:46:16 AM	{"measurement_or_fact_specific.tab":413020,"occurrence_specific.tab":413020,"reference.tab":55234,"taxon.tab":122658,"vernacular_name.tab":9124,"time_elapsed":{"sec":468.82,"min":7.81,"hr":0.13}} eol-archive
BF	Monday 2019-10-14 04:19:54 AM	{"measurement_or_fact_specific.tab":413020,"occurrence_specific.tab":404891,"reference.tab":55234,"taxon.tab":122658,"vernacular_name.tab":9124,"time_elapsed":{"sec":461.29,"min":7.69,"hr":0.13}} all eol-archive at this point.
BF	Monday 2019-11-25 09:20:28 AM	{"measurement_or_fact_specific.tab":413020, "occurrence_specific.tab":404891, "reference.tab":55234, "taxon.tab":122658, "vernacular_name.tab":9124,"time_elapsed":{"sec":454.81,"min":7.58,"hr":0.13}}
BF	Tue 2021-01-05 11:18:15 PM	    {"measurement_or_fact_specific.tab":413020, "occurrence_specific.tab":404891, "reference.tab":55234, "taxon.tab":122658, "vernacular_name.tab":9124, "time_elapsed":{"sec":643.33, "min":10.72, "hr":0.18}}
BF	Tue 2021-01-26 08:11:48 PM	    {"measurement_or_fact_specific.tab":413020, "occurrence_specific.tab":404891, "reference.tab":55234, "taxon.tab":122658, "vernacular_name.tab":9124, "time_elapsed":{"sec":589.04, "min":9.82, "hr":0.16}}
BF	Wed 2022-12-14 08:58:21 AM	    {"measurement_or_fact_specific.tab":413020, "occurrence_specific.tab":404891, "reference.tab":55234, "taxon.tab":122658, "vernacular_name.tab":9124, "time_elapsed":{"sec":621.19, "min":10.35, "hr":0.17}}
BF	Tue 2023-02-14 08:58:20 AM	    {"measurement_or_fact_specific.tab":413020, "occurrence_specific.tab":404891, "reference.tab":55234, "taxon.tab":122658, "vernacular_name.tab":9124, "time_elapsed":{"sec":619.08, "min":10.32, "hr":0.17}}
*/

/*
latest status: https://eol-jira.bibalex.org/browse/DATA-1919?focusedCommentId=67375&page=com.atlassian.jira.plugin.system.issuetabpanels:comment-tabpanel#comment-67375
Hi Jen,
We've been refreshing BrazilianFlora monthly for quite sometime now.
But at some point the source file became un-available.
wget http://ipt.jbrj.gov.br/jbrj/archive.do?r=lista_especies_flora_brasil -O lista_especies_flora_brasil.zip

And our connector just kept on using the last downloaded version.
Here is the latest numbers now:
{"MoF":413020, "occurrence":404891, "reference.tab":55234, "taxon.tab":122658, "vernacular_name.tab":9124}
[OpenData|https://opendata.eol.org/dataset/brazilian-flora/resource/04e94dff-d997-4e3f-946c-2c4bf5173256]
Thanks.
*/

/* ========== compilation steps: Dec 16, 2026
Two PHP scripts made it, one after the other, from a copy of the Flora do Brasil archive downloaded on Oct 8, 2019.

1. update_resources/connectors/brazilian_flora.php (library lib/connectors/BrazilianFloraAPI.php, called through DwCA_Utility.php, resource ID BF):
   - Input: lista_especies_flora_brasil.zip, the Flora do Brasil IPT archive.
     - It reads the local copy at webroot/other_files/GBIF_DwCA/lista_especies_flora_brasil.zip, dated Oct 8, 2019.
     - Its notes say the online copy is "not available in eol-archive anymore".
     - Since Dec 28, 2026 it reads CONTENT_RESOURCE_LOCAL_PATH . "lista_especies_flora_brasil.zip" instead (see "How to get the source zip file" below).
   - What it reads: Taxon, VernacularName, Reference, SpeciesProfile and Distribution. Traits come from SpeciesProfile and Distribution.
   - Output: BF.tar.gz, dated May 16, 2025.
2. update_resources/connectors/mov_taxaRef_toMOF.php ({"resource_id": "Brazilian_Flora"}, library lib/connectors/Mov_TaxaRef_2MOF_API.php):
   - Input: BF.tar.gz.
   - What it does: moves each taxon's reference onto that taxon's trait rows (Jen's request in DATA-1919).
   - Output: Brazilian_Flora.tar.gz (May 16, 2025). This is the file on Zenodo and the one our job starts from.

I checked the chain by comparing the tables: BF.tar.gz and Brazilian_Flora.tar.gz have the same occurrence and vernacular tables. 
The taxon, trait and reference tables differ, which is what step 2 changes.

How to get the source zip file:
From: https://ipt.jbrj.gov.br/jbrj/resource?r=lista_especies_flora_brasil
Get the URL: https://ipt.jbrj.gov.br/jbrj/archive.do?r=lista_especies_flora_brasil&v=393.434
Download: 
wget -c "https://ipt.jbrj.gov.br/jbrj/archive.do?r=lista_especies_flora_brasil&v=393.434" -O lista_especies_flora_brasil.zip

This is now automatic (Dec 28, 2026): refresh_source_zip() below, run at the start of every run.
- The zip processed:  CONTENT_RESOURCE_LOCAL_PATH . "lista_especies_flora_brasil.zip"
- Its version stamp:  CONTENT_RESOURCE_LOCAL_PATH . "lista_especies_flora_brasil.zip.version" (e.g. "v393.434")
- It asks IPT for the latest version, with no &v= in the URL: https://ipt.jbrj.gov.br/jbrj/archive.do?r=lista_especies_flora_brasil
  A HEAD request only: IPT names the version in its answer, e.g. filename="dwca-lista_especies_flora_brasil-v393.434.zip".
- Same version as the stamp: no download; the zip we have is used.
- A new version: it is downloaded to a .tmp file and checked with "unzip -t". The previous zip is kept as
  lista_especies_flora_brasil_v<old version>.zip, then the new zip and its stamp replace the old ones.
- IPT can't be reached or the download fails: the zip we have is used (with a WARNING). No zip at all: the run stops.
- To force a download: delete the .version file.
The old copy, before this change: /Volumes/AKiTiO4/other_files/GBIF_DwCA/lista_especies_flora_brasil.zip

Conversation: /Volumes/Crucial_2TB/Desktop_Main/Clause_sessions/DwCA_connectors
========== */

include_once(dirname(__FILE__) . "/../../config/environment.php");
$timestart = time_elapsed();
// $GLOBALS['ENV_DEBUG'] = true;

$resource_id = 'BF'; //'brazilian_flora';

// $dwca_file = "https://editors.eol.org/other_files/GBIF_DwCA/lista_especies_flora_brasil.zip"; //interestingly not available in eol-archive anymore.
// $dwca_file = LOCAL_HOST."/other_files/GBIF_DwCA/lista_especies_flora_brasil.zip"; //still available locally Mac Studio
$dwca_file  = CONTENT_RESOURCE_LOCAL_PATH . "lista_especies_flora_brasil.zip"; //new path since Dec 28, 2026
$source_url = "https://ipt.jbrj.gov.br/jbrj/archive.do?r=lista_especies_flora_brasil"; //always the latest version
if(!refresh_source_zip($dwca_file, $source_url)) exit("\nERROR: no source zip to process [$dwca_file]\n");

process_resource_url($dwca_file, $resource_id, $timestart);

// $elapsed_time_sec = time_elapsed() - $timestart;
// echo "\n\n";
// echo "elapsed time = " . $elapsed_time_sec/60 . " minutes \n";
// echo "elapsed time = " . $elapsed_time_sec/60/60 . " hours \n";
// echo "\nDone processing.\n";
/* 
The vernacularname file looks pretty good as is.
*/
function refresh_source_zip($zip, $url)
{   /* Downloads the IPT archive only when IPT has a version we don't have yet (see "How to get the source zip file" above).
       Returns true when $zip is there to be processed, false when there is no zip at all. */
    $stamp = $zip . ".version";
    $have  = is_file($zip) && filesize($zip) > 0;
    $old   = is_file($stamp) ? trim((string) @file($stamp, FILE_IGNORE_NEW_LINES)[0]) : '';
    echo "\nSource zip: [$zip]" . ($have ? " (stamp: " . ($old !== '' ? $old : "none") . ")" : " (not there yet)") . "\nAsking IPT for its latest version...\n";

    // 1. HEAD request: which version does IPT have?
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_NOBODY => true, CURLOPT_HEADER => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
                                 CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => 'EOL-connector'));
    $headers = (string) curl_exec($ch);
    $code    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error   = curl_error($ch);
    curl_close($ch);
    $version  = preg_match('/^content-disposition:.*?-v([0-9][0-9.]*)\.zip/mi', $headers, $m) ? "v" . $m[1] : '';
    $modified = preg_match('/^last-modified:\s*(.+?)\s*$/mi', $headers, $m) ? $m[1] : '';
    $latest   = $version !== '' ? $version : $modified; // the version when IPT names it, else its date
    if($code != 200 || $latest === '') {
        $why = $code != 200 ? "HTTP $code" . ($error ? ", $error" : '') : "no version or date in its answer";
        if($have) { echo "WARNING: could not get IPT's latest version ($why). Using the zip we have" . ($old !== '' ? " [$old]" : '') . ".\n"; return true; }
        echo "ERROR: could not get IPT's latest version ($why), and there is no zip yet.\n"; return false;
    }
    echo "IPT has: [$latest]" . ($modified ? " (Last-Modified: $modified)" : '') . "\n";

    // 2. Same version as ours: no download
    if($have && $old === $latest) { echo "Source zip unchanged [$latest]: no download.\n"; return true; }

    // 3. A new version (or no zip, or no stamp): download to a .tmp file and check it
    echo "Downloading [$latest]" . ($have ? ", to replace [" . ($old !== '' ? $old : "no stamp") . "]" : '') . "...\n";
    $tmp = $zip . ".tmp";
    $ok = false;
    if($fh = fopen($tmp, 'w')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true,
                                     CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_TIMEOUT => 3600, CURLOPT_USERAGENT => 'EOL-connector'));
        $ok    = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fh);
    }
    else $error = "cannot write [$tmp]";
    if($ok) { // a whole, readable zip, with a meta.xml
        exec("unzip -tq " . escapeshellarg($tmp) . " 2>&1", $out, $rc);
        $list = shell_exec("unzip -Z1 " . escapeshellarg($tmp) . " 2>/dev/null");
        if($rc !== 0 || !preg_match('/^meta\.xml$/m', (string) $list)) { $ok = false; $error = "the download is not a valid DwCA zip: " . trim((string) @$out[1] ?: (string) @$out[0]); }
    }
    if(!$ok) {
        @unlink($tmp);
        if($have) { echo "WARNING: download failed ($error). Using the zip we have" . ($old !== '' ? " [$old]" : '') . ".\n"; return true; }
        echo "ERROR: download failed ($error), and there is no zip yet.\n"; return false;
    }

    // 4. Keep the previous zip, then put the new one and its stamp in place
    if($have) {
        $label  = $old !== '' ? $old : "until_" . date("Y-m-d", filemtime($zip));
        $backup = dirname($zip) . "/" . pathinfo($zip, PATHINFO_FILENAME) . "_" . preg_replace('/[^A-Za-z0-9._-]+/', '_', $label) . ".zip";
        if(rename($zip, $backup)) echo "Previous zip kept as: [$backup]\n";
        else echo "WARNING: could not keep the previous zip as [$backup]; it is replaced.\n";
    }
    if(!rename($tmp, $zip)) { echo "ERROR: could not move [$tmp] to [$zip].\n"; return is_file($zip); }
    file_put_contents($stamp, $latest . "\n" . ($modified ? "Last-Modified: $modified\n" : '') . "Downloaded: " . date("Y-m-d H:i:s T") . "\n");
    echo "Source zip updated to [$latest] (" . number_format(filesize($zip)) . " bytes).\n";
    return true;
}
function process_resource_url($dwca_file, $resource_id, $timestart)
{
    require_library('connectors/DwCA_Utility');
    $func = new DwCA_Utility($resource_id, $dwca_file);

    /* Orig in meta.xml has capital letters. Just a note reminder.
    rowType="http://rs.tdwg.org/dwc/terms/Taxon">
    rowType="http://rs.gbif.org/terms/1.0/VernacularName">
    rowType="http://rs.gbif.org/terms/1.0/SpeciesProfile">
    rowType="http://rs.gbif.org/terms/1.0/Reference">
    rowType="http://rs.gbif.org/terms/1.0/Distribution">
    rowType="http://rs.tdwg.org/dwc/terms/ResourceRelationship">    IGNORE
    rowType="http://rs.gbif.org/terms/1.0/TypesAndSpecimen">        IGNORE
    */

    $preferred_rowtypes = array(); //all tables processed elsewhere in BrazilianFloraAPI
    /* These will be processed in BrazilianFloraAPI.php which will be called from DwCA_Utility.php
    vernacularname, Taxon, Reference, SpeciesProfile, Distribution
    */
    $func->convert_archive($preferred_rowtypes);
    Functions::finalize_dwca_resource($resource_id, false, true, $timestart); //true: delete the BF/ folder once BF.tar.gz is made (Dec 28, 2026)
}
?>