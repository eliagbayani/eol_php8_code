<?php
namespace php_active_record;
/* This analyzes the MoF extension
php update_resources/connectors/analyze_MoF.php _ '{"resource_id": "fishbase_final"}' //fishbase_final.tar.gz
php update_resources/connectors/analyze_MoF.php _ '{"resource_id": "13318109_AmphibiaWeb_finale"}'
    Also replaces each reference identifier with its DOI_URL found by Full Reference Search ('matched' or 'possible'),
    and every referenceID with it. See "References" in lib/connectors/AnalyzeMoF_API.php.
    Options for that search (Nov 25, 2026), as in do_full_reference_search.php; without them: no year limit, DataCite on (as before):
      "min_year": 1900         -> references published before 1900 are 'skipped', not searched (they keep their identifier)
      "datacite_search": false -> CrossRef only
      "other_year_search": false -> no second search without the year for 'not found' rows (Dec 4, 2026). Its finds are few and only
                                    'possible' (GloBI: 76 in 12,750 calls), so it is worth leaving out of big runs. e.g. GloBI:
php update_resources/connectors/analyze_MoF.php _ '{"resource_id": "globi_assoc-with-hC_neo4j_1_eolID", "supplied_name": "GloBI", "other_year_search": false}'
    e.g. Brazilian Flora, with the same options as its Full Reference Search run (so every lookup comes from the cache):
php update_resources/connectors/analyze_MoF.php _ '{"resource_id": "<Brazilian Flora id>", "min_year": 1900, "datacite_search": false}'
    "supplied_name" (Nov 27, 2026): a short name for the resource (letters, digits, '_' or '-'). Last step: every reference without a DOI gets it
    as a prefix, in reference.tab and in every referenceID that uses it, e.g. e08f2f16ad18c5858f490e8ec7778dc3 -> AmphibiaW_e08f2f16ad18c5858f490e8ec7778dc3.
    Without it, those identifiers are kept as they are.
php update_resources/connectors/analyze_MoF.php _ '{"resource_id": "13318109_AmphibiaWeb-with-hC_neo4j_1_eolID", "supplied_name": "AmphibiaW"}'
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
// /* during development
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
$GLOBALS['ENV_DEBUG'] = true; //set to true during development
// */
ini_set('memory_limit','10096M');
$timestart = time_elapsed();

// print_r($argv);
$params['jenkins_or_cron'] = @$argv[1]; //not needed here
$param                     = json_decode((string) @$argv[2], true); // print_r($param); exit;
if(!is_array($param) || empty($param['resource_id'])) { // (Nov 25, 2026) say why, and stop before any work
    echo "\nERROR: the parameters can't be used: " . (!is_array($param) ? "they aren't valid JSON (" . json_last_error_msg() . ")" : "no \"resource_id\"") . ". Nothing was done. Got: [" . @$argv[2] . "]";
    if(!is_array($param) && preg_match('/^\s*(#|\/\/)/m', (string) @$argv[2])) echo "\nA line starts with # or //: JSON has no comments. Delete that line, or move it outside the quotes (in Jenkins, below the command).";
    echo "\ne.g. php analyze_MoF.php _ '{\"resource_id\": \"13318109_AmphibiaWeb_finale\"}'\n";
    exit(1);
}
// Full Reference Search options for the references (Nov 25, 2026): passed on as given; checked here, before any work
$frs_options = array_intersect_key($param, array_flip(array('min_year', 'datacite_search', 'other_year_search')));
require_library('connectors/ZenodoTraitBankAPI'); // GenerateTB_Files_Functions needs it (as in do_full_reference_search.php)
require_library('connectors/GenerateTB_Files_Functions');
require_library('connectors/FullReferenceSearchAPI');
if(($err = FullReferenceSearchAPI::options_error($frs_options)) !== '') { echo "\nERROR: $err. Nothing was done.\n"; exit(1); }
// "supplied_name" (Nov 27, 2026): prefix for the identifiers of the references without a DOI; checked here, before any work
$supplied_name = null;
if(array_key_exists('supplied_name', $param)) {
    $supplied_name = is_string($param['supplied_name']) ? trim($param['supplied_name']) : '';
    if(!preg_match('/^[A-Za-z0-9_-]+$/', $supplied_name)) { echo "\nERROR: \"supplied_name\" must be letters, digits, '_' or '-' (e.g. \"AmphibiaW\"). Got: [" . json_encode($param['supplied_name']) . "]. Nothing was done.\n"; exit(1); }
}
$resource_id = $param['resource_id'];

$tmp_id = $param['resource_id']; //e.g. "fishbase_final"
$dwca_file = DOC_ROOT . "/applications/content_server/resources/".$tmp_id.".tar.gz";
$resource_id .= "_analyzed"; //the DwCA with MoF extension analyzed

// /* Lock: only one run per resource at a time. Two runs of the same resource share the same working folder
// ([resource_id]_working) and corrupt each other's output (e.g. WoRMS_finale on 2026-11-18: empty agent.tab, crash).
// flock() is released automatically when this process ends, even on a crash, so a stale .lock file is harmless.
$lock_file = CONTENT_RESOURCE_LOCAL_PATH . $resource_id . ".lock";
$lock = fopen($lock_file, 'c+');
if(!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $holder = $lock ? trim(stream_get_contents($lock)) : '';
    echo "\nERROR: [$resource_id] is already being generated by another run".($holder ? " ($holder)" : "").".\n";
    echo "Lock file: $lock_file\nWait for that run to finish, then try again. Will terminate.\n";
    exit(1); // non-zero, so a Jenkins job is marked as failed
}
ftruncate($lock, 0); fwrite($lock, "started ".date('Y-m-d H:i:s T')." by pid ".getmypid()." on ".gethostname()); fflush($lock);
// */

process_resource_url($dwca_file, $resource_id, $timestart, $frs_options, $supplied_name);

flock($lock, LOCK_UN); fclose($lock); @unlink($lock_file);

function process_resource_url($dwca_file, $resource_id, $timestart, $frs_options = array(), $supplied_name = null)
{
    require_library('connectors/DwCA_Utility');
    $params['resource'] = "analyze_MoF";
    $params['frs_options'] = $frs_options; // for AnalyzeMoF_API's Full Reference Search
    // (Nov 27, 2026) for AnalyzeMoF_API: the prefix for references without a DOI, and the rowtypes left out of the output
    // (media, agent, vernacular), whose rows then don't count as using a reference
    $params['analyze_options'] = array('supplied_name' => (string) $supplied_name,
        'discarded_rowtypes' => array('http://eol.org/schema/media/document', 'http://eol.org/schema/agent/agent', 'http://rs.gbif.org/terms/1.0/vernacularname'));
    $func = new DwCA_Utility($resource_id, $dwca_file, $params);
    $preferred_rowtypes = array();
    $excluded_rowtypes = array();

    $excluded_rowtypes = array('http://eol.org/schema/association', 'http://rs.tdwg.org/dwc/terms/measurementorfact', 'http://rs.tdwg.org/dwc/terms/occurrence');
    // these 3 will be processed in AnalyzeMoF_API.php. The rest will be saved in DwCA_Utility.php.

    // media, agent, and vernacular name files can be discarded.
    $excluded_rowtypes[] = 'http://eol.org/schema/media/document';
    $excluded_rowtypes[] = 'http://eol.org/schema/agent/agent';
    $excluded_rowtypes[] = 'http://rs.gbif.org/terms/1.0/vernacularname';

    // Reference and Taxon are written in AnalyzeMoF_API.php too: each reference identifier becomes its DOI_URL (Full Reference Search),
    // and every referenceID (also in Taxon) is changed with it (Nov 20, 2026).
    $excluded_rowtypes[] = 'http://eol.org/schema/reference/reference';
    $excluded_rowtypes[] = 'http://rs.tdwg.org/dwc/terms/taxon';

    /* This will be processed in AnalyzeMoF_API.php which will be called from DwCA_Utility.php */
    $func->convert_archive($preferred_rowtypes, $excluded_rowtypes);
    Functions::finalize_dwca_resource($resource_id, false, true, $timestart);

    // recursive_rmdir(CONTENT_RESOURCE_LOCAL_PATH . '/'.$resource_id.'_working');
    // unlink(CONTENT_RESOURCE_LOCAL_PATH . '/'.$resource_id.'_working.tar.gz');
}
?>