<?php 
namespace php_active_record;
/* Convert Zenodo TraitBank datasets to EOL DwCA
start Oct 2, 2026:
php convert_new_model_2DwCA.php _ '{"concept_id": "23067562" , "redownload_zip_file_YN": 0}'    -> Biochemistry and Natural Products

(Dec 22, 2026) The Data Managers' occurrences file (occurrence(s).tsv|.txt; Biochemistry, Body Size): each row goes with the trait row whose
measurementID equals its occurrenceID. Its fields (not occurrenceID, taxonID) go to occurrence_specific.tab (e.g. bodyPart) or, if only the MoF
extension has them, to measurement_or_fact_specific.tab (measurementUnit, measurementRemarks, Concentration), where the trait row has no value
of its own. So analyze_MoF checks them. Traits.tsv and Occurrences.tsv stay as the Data Managers gave them. The log has a block:
"Occurrences file [occurrences.txt]: ... linked to a trait ...". See ConvertNewModel_2DwCA::load_source_occurrences().
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
// /* during development
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
$GLOBALS['ENV_DEBUG'] = true; //set to true during development
// */
ini_set('memory_limit','8096M'); //required for GloBI
$timestart = time_elapsed();
// print_r($argv);
$params['jenkins_or_cron'] = @$argv[1]; //not needed here
$param                     = json_decode(@$argv[2], true); //print_r($param); exit;
/* (Dec 22, 2026) A convert that stops before its end ends with exit code 1, so the Jenkins build stops at this step and shows FAILURE.
   Its ERRORs (e.g. "ERROR: No sources.tsv (the master References file)", "ERROR: Cannot get Zenodo info.", here or in ZenodoTraitBankAPI)
   are exit("...") calls, which end with exit code 0: Jenkins went on, and the next steps re-processed the previous build's converted archive
   (Sexual Systems and Characters, build 23, Dec 12: a Zenodo SSL error at the Sources lookup; also its build 19, Nov 8). A fatal error too. */
$GLOBALS['convert_finished'] = false;
register_shutdown_function(function () {
    if (!empty($GLOBALS['convert_finished'])) return;
    echo "\nERROR: the convert stopped before its end (see the ERROR above): exit code 1, so the Jenkins build stops here.\n";
    exit(1);
});
process_resource_url($param, $timestart);
$GLOBALS['convert_finished'] = true;
function process_resource_url($param, $timestart)
{
    // require_library('connectors/DwCA_Utility');
    // $params['resource'] = "convert_model_2DwCA";
    // $func = new DwCA_Utility($resource_id, $dwca_file, $params);
    // $preferred_rowtypes = array();
    // $excluded_rowtypes = array();
    // /* This will be processed in ConvertNewModel_2DwCA.php.php which will be called from DwCA_Utility.php */
    // $func->convert_archive($preferred_rowtypes, $excluded_rowtypes);

    $resource_id = $param['concept_id'];
    $concept_id = $param['concept_id'];

    require_library('connectors/ZenodoTraitBankAPI');
    $func = new ZenodoTraitBankAPI();
    $title = $func->get_zenodo_title_using_conceptID($concept_id);
    $folder = $func->get_dataset_folder_name($concept_id, $title);

    // $resource_id .= "_2dwca";
    $param['resource_id'] = $resource_id;
    $path_to_archive_directory = CONTENT_RESOURCE_LOCAL_PATH . '/' . $folder . '_working/';
    $archive_builder = new \eol_schema\ContentArchiveBuilder(array("directory_path" => $path_to_archive_directory));

    require_library('connectors/ConvertNewModel_2DwCA');
    $func = new ConvertNewModel_2DwCA($archive_builder, $param);
    $func->convert_2DwCA($param['concept_id']); //main operation
    /*$func->generate_measurements_values_associations(); exit("\n-end test utility-\n"); */ //test utility, working OK
    echo "\nend: [$resource_id]\n";
    Functions::finalize_dwca_resource($folder, false, true, $timestart);
    if($func->undefined_refs_line) echo "\n" . $func->undefined_refs_line . "\n"; // (Dec 7, 2026) the candidates for the unmappable list, last thing shown
}
?>