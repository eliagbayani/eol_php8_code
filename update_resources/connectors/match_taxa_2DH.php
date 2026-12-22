<?php
namespace php_active_record;
/* This matches any DwCA taxa extension to Dynamic Hierarchy. Uses Katja's instructions:
https://github.com/EOL/ContentImport/issues/33

clients: for neo4j trait resources
php match_taxa_2DH.php _ '{"resource_id": "Brazilian_Flora"                             ,"resource_type": "legacy_dwca"}'
php match_taxa_2DH.php _ '{"resource_id": "globi_assoc"                                 ,"resource_type": "legacy_dwca"}'
php match_taxa_2DH.php _ '{"resource_id": "WoRMS2EoL"                                   ,"resource_type": "legacy_dwca"}'
php match_taxa_2DH.php _ '{"resource_id": "23067562_Bioc_and_Natu_Prod-with-hC_neo4j_1" ,"resource_type": "TB_dwca"}'
php match_taxa_2DH.php _ '{"resource_id": "13318109_AmphibiaWeb-with-hC_neo4j_1", "AncestryIndexVer": "new", "resource_type": "legacy_dwca"}'

The taxon table must have a canonicalName column (Dec 2, 2026). It isn't from the data provider: run_gnparser_dwca.php, the step before this one,
adds it (e.g. 24478349_Arthropod_Trop_Ecol-with-hC -> 24478349_Arthropod_Trop_Ecol-with-hC_neo4j_1). Without it the run stops with an ERROR before
the DH is loaded. A blank value in a row is normal (gnparser couldn't parse the name): that taxon is written unmatched, as "excluded: no canonicalName".

Synonym matches (DH synonyms, incl. Step 5) are made only when the taxon's taxonRank is species|variety|subspecies|form|infraspecific name.
A blank taxonRank gets no synonym match (24Nov2026).
Orthographic variants (24Nov2026): a taxon of those ranks still unmatched is matched through gnparser's stemmed canonical to a DH name with the same stem
that passes the rank and ancestry tests (best: accepted > synonym, same rank, same Ancestry Index group; a tie stays unmatched).
taxonMap 'auto', taxonRemarks "orthographic variant of [DH name]". DH stems are cached in tbHierarchyV092_stemmed.tsv, built once next to the DH file. "AncestryIndexVer" is not used; the Ancestry Index is always the 'new' one.

The STATS block at the end of the log is also saved as a text file (Dec 22, 2026), in the dataset's neo4j_analyzed/ folder (next to analyze_MoF's reports):
  TB_dwca:     TB_files/23072351_Corals_TraitBank/neo4j_analyzed/23072351_Corals_name_matching_stats_YYYY-MM-DD.txt
  legacy_dwca: TB_files_from_DwCA/FishBase_TraitBank/neo4j_analyzed/fishbase_name_matching_stats_YYYY-MM-DD.txt
  The Data Managers' datasets (TB_dwca): generate_TB_files.php adds a taxonKeys table at its end (Dec 22, 2026): per taxonMap, how many taxa
  kept the Data Managers' taxonKey, got ours, or had theirs replaced by ours.

These ff. workspaces work together:
- generate_higherClassification_8.code-workspace
- DHConnLib_8.code-workspace
- GNParserAPI_8.code-workspace
- DwCA_MatchTaxa2DH.code-workspace
- UseEOLidInTaxon.code-workspace
- GenerateCSV_4Neo4j.code-workspace

Possible resource_type values are: 'legacy_dwca' and 'TB_dwca'
==================================================================== generate tar.gz
tar -czf protisten_v2_Eli.tar.gz protisten_v2_Eli/
*/

include_once(dirname(__FILE__) . "/../../config/environment.php");
// /* during development
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
$GLOBALS['ENV_DEBUG'] = true; //set to true during development
// */
ini_set('memory_limit','13096M'); //8096M orig | TreatmentBank needs 10096M 12096M | GBIF data coverage needs 11096M | GloBI needs 13096M
$timestart = time_elapsed();

/* file() converts rows into an array
$old = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/TreatmentBank_old.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/TreatmentBank_new.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$old = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/AntWeb_old.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/AntWeb_new.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$old = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/Brazilian_Flora_old.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/Brazilian_Flora_new.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$old = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/WoRMS_old.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/WoRMS_new.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$old = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/wikipedia_en_traits_old.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/wikipedia_en_traits_new.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$old = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/globi_assoc_old.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = file(CONTENT_RESOURCE_LOCAL_PATH.'/for_Katja/globi_assoc_new.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$diff = array_diff($old, $new);
sort($diff);
print_r($diff); 
echo "\nold: [".count($old)."]";
echo "\nnew: [".count($new)."]";
echo "\ndiff: [".count($diff)."]";
exit("\n -globi_assoc- \n");
*/

// print_r($argv);
$params['jenkins_or_cron'] = @$argv[1]; //not needed here
$param                     = json_decode(@$argv[2], true); // print_r($param); exit;
$resource_id = $param['resource_id'];
echo "\nRunning resource_id: [$resource_id]\n";

if(!isset($param['resource_type'])) exit("\nERROR: resource_type not set.\n");

/* One run at a time (Dec 1, 2026): every run loads the whole Dynamic Hierarchy (5.4 million rows, 8-13 GB),
   and two at once ran out of memory in the Jenkins container (TB 005 + TB 002 were both killed on Nov 30).
   A second run waits here for its turn, with a message saying which run is ahead; it is not an error.
   The lock is released when this process ends, however it ends (finished, failed or killed). */
$GLOBALS['match_taxa_2DH_lock'] = wait_for_turn_to_load_DH($param['resource_id']); // keep the handle open until the run ends

$source_id = $resource_id; //e.g. "Brazilian_Flora-with-hC_neo4j_1" -> source file
$dwca_file = DOC_ROOT . "/applications/content_server/resources/".$source_id.".tar.gz";
$resource_id .= "_eolID"; //the DwCA with the new column eolID from DH -> target file
$param['resource_id'] = $resource_id;

process_resource_url($dwca_file, $param, $timestart);

function process_resource_url($dwca_file, $param, $timestart)
{
    $resource_id = $param['resource_id'];
    require_library('connectors/DwCA_Utility');
    $params['resource'] = "match_taxa_2DH";
    $params['resource_type'] = $param['resource_type'];
    $func = new DwCA_Utility($resource_id, $dwca_file, $params);

    $preferred_rowtypes = array("http://rs.gbif.org/terms/1.0/vernacularname", "http://eol.org/schema/reference/reference", 
        "http://rs.tdwg.org/dwc/terms/occurrence", "http://rs.tdwg.org/dwc/terms/measurementorfact", "http://eol.org/schema/association",    
        "http://eol.org/schema/agent/agent", "http://eol.org/schema/media/document");
    $preferred_rowtypes[] = "http://rs.gbif.org/terms/1.0/reference"; //just in case used by some DwCA
    $excluded_rowtypes = array('http://rs.tdwg.org/dwc/terms/taxon');

    /* This will be processed in DwCA_MatchTaxa2DH.php which will be called from DwCA_Utility.php */
    $func->convert_archive($preferred_rowtypes, $excluded_rowtypes);
    Functions::finalize_dwca_resource($resource_id, false, true, $timestart);
}
function wait_for_turn_to_load_DH($resource_id)
{
    $lock_file = '/tmp/match_taxa_2DH.lock'; // shared by every run in the same container
    $fp = @fopen($lock_file, 'c+');
    if(!$fp) {
        echo "\nWARNING: cannot open the lock file [$lock_file], so this run does not wait for its turn.\n";
        return false;
    }
    $check_every = 30;  // seconds
    $remind_every = 300; // seconds
    $waited = 0; $last_ahead = '';
    while(!flock($fp, LOCK_EX | LOCK_NB)) {
        $ahead = describe_run_ahead($fp);
        if($waited == 0 || $ahead['id'] !== $last_ahead || $waited % $remind_every == 0) {
            $line = str_repeat('-', 100);
            if($waited == 0) {
                echo "\n$line\nWAITING FOR TURN: only one match_taxa_2DH runs at a time.";
                echo "\n  Ahead of this job: " . $ahead['text'];
                echo "\n  Why: each run loads the whole Dynamic Hierarchy (5.4 million rows, 8-13 GB of memory); two at once run out of memory and both get killed.";
                echo "\n  Nothing to do: this job starts by itself when it is its turn. Other jobs may be waiting too; the next turn goes to whichever checks first.";
                echo "\n  (checks every $check_every seconds; a reminder every " . ($remind_every/60) . " minutes)\n$line\n";
            }
            else echo "\nSTILL WAITING (" . round($waited/60) . " min so far). Ahead of this job: " . $ahead['text'] . "\n";
            $last_ahead = $ahead['id'];
        }
        sleep($check_every);
        $waited += $check_every;
    }
    if($waited) echo "\nTURN STARTED after waiting " . round($waited/60) . " min. Loading the Dynamic Hierarchy now.\n";
    // tell the runs that come after this one who is ahead of them
    $me = array('resource_id' => $resource_id, 'job' => (string) getenv('JOB_NAME'), 'build' => (string) getenv('BUILD_NUMBER'), 'started' => time(), 'pid' => getmypid());
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($me)); fflush($fp);
    return $fp;
}
function describe_run_ahead($fp)
{
    rewind($fp);
    $r = json_decode((string) stream_get_contents($fp), true);
    if(!is_array($r) || !@$r['resource_id']) return array('id' => '?', 'text' => "another match_taxa_2DH run (details not written yet)");
    $text = "[" . $r['resource_id'] . "]";
    if(@$r['job']) $text .= " (Jenkins: " . basename($r['job']) . ($r['build'] ? " #" . $r['build'] : '') . ")";
    $text .= ", running for " . round((time() - $r['started'])/60) . " min";
    return array('id' => $r['pid'] . '_' . $r['started'], 'text' => $text);
}
?>