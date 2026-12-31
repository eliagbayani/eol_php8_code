<?php
namespace php_active_record;
/*
Processes a DwCA file, preferably an EOL DwCA file.
For non-EOL DwCA file, the result archive will only consist of extensions and fields that are understood by the EOL DwCA.
*Another similar library is DWCA_Utility_cmd.php. This one will process a DwCA taxa extension (taxon.tab/txt/tsv). And this one is run as command-line in terminal.

$ php dwca_utility.php jenkins '{"resource_id": "704"}'                                 //with jenkins (in eol-archive). Just plain conversion to EOL DwCA
$ php dwca_utility.php jenkins '{"resource_id": "704", "task": "gen_hC_using_pID"}'     //with jenkins (in eol-archive), and with higherClassification
$ php dwca_utility.php _       '{"resource_id": "704", "task": "gen_hC_using_pID"}'      
$ php dwca_utility.php _       '{"resource_id": "Brazilian_Flora_ancestry", "task": "gen_hC_using_ancestry"}'

php dwca_utility.php _         '{"resource_id": "23067562_Bioc_and_Natu_Prod", "task": "gen_hC_using_ancestry", "resource_type": "TB_dwca"}'
php dwca_utility.php _         '{"resource_id": "23073330_Botany_Lite", "task": "gen_hC_using_ancestry", "resource_type": "TB_dwca", "todo_with_hC": "overwrite hC with ancestry if available"}'

(Dec 31, 2026) "gen_hC_using_pID_and_ancestry": higherClassification merged from the parentNameUsageID chain AND the kingdom..genus columns,
placed by Katja's rank sequence (ContentImport #54, comments 8229691755, 8230870319). For legacy DwCAs whose columns and parent links complement
each other; leaves out WoRMS's root Biota, subgenera and placeholders ("NA", "incertae sedis"), except a group's "incertae sedis" in the
columns (e.g. WoRMS's "Plantae incertae sedis"): kept for step 3, whose Ancestry Index uses such names; step 7's "ancestry_in_hC": 1 removes it. See DwCA_Utility::get_higherClassification_merged().
php dwca_utility.php _         '{"resource_id": "Brazilian_Flora", "task": "gen_hC_using_pID_and_ancestry", "resource_type": "legacy_dwca"}'
php dwca_utility.php _         '{"resource_id": "WoRMS",           "task": "gen_hC_using_pID_and_ancestry", "resource_type": "legacy_dwca"}'
Their step 7 (process_legacy_dwca.php convert_dwca_to_new_input_files) then takes "ancestry_in_hC": 1.

"todo_with_hC" (optional; a TB_dwca whose taxon.tab already has higherClassification otherwise stops, with no -with-hC file):
    "compute hC only if it is blank"            - computes hC only where higherClassification is blank; the others are kept.
    "overwrite hC with ancestry if available"   - (Nov 30, 2026) the hC from the ancestry columns (kingdom ... genus) replaces the existing one;
                                                  where they give none, the existing one is kept. e.g. 23073330_Botany_Lite: 'Archaeplastida' -> 'Euphorbiaceae|'

These ff. workspaces work together:
- generate_higherClassification_8.code-workspace
- DHConnLib_8.code-workspace
- GNParserAPI_8.code-workspace
- DwCA_MatchTaxa2DH.code-workspace
- UseEOLidInTaxon.code-workspace
- GenerateCSV_4Neo4j.code-workspace

Possible resource_type values are: 'legacy_dwca' and 'TB_dwca'
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
require_library('connectors/DwCA_Utility');
$timestart = time_elapsed();
// /* dev only
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
// */
// ini_set("memory_limit","4000M");
// $GLOBALS['ENV_DEBUG'] = true;
//===========================================================================================new - start -- handles cmdline params
// print_r($argv);
$params                     = json_decode(@$argv[2], true); // print_r($param); exit;
$params['jenkins_or_cron']  = @$argv[1]; //not needed here
print_r($params);
$resource_id = $params['resource_id'];
$task = $params['task'];
$resource_type = @$params['resource_type'];

if($resource_id == 704) $dwca_file = "https://opendata.eol.org/dataset/7a17dc15-cb08-4e41-b901-6af5fd89bcd7/resource/3c56c4e4-3be7-463b-b958-22fbc560cf0d/download/pantheria.zip";
else { // the rest goes here
    $dwca_file = CONTENT_RESOURCE_LOCAL_PATH.$resource_id.".tar.gz";
    /* can be deleted
    if(is_dir(CONTENT_RESOURCE_LOCAL_PATH.$resource_id)) {}
    elseif(file_exists(CONTENT_RESOURCE_LOCAL_PATH.$resource_id.".tar.gz")) {} //e.g. those dwca generated from spreadsheet_2_dwca.php
    else exit("\nProgram will terminate. Invalid resource_id [$resource_id].\n\n");
    */
}
if(in_array($task, array('gen_hC_using_pID', 'gen_hC_using_ancestry', 'gen_hC_using_pID_and_ancestry'))) $resource_id .= "-with-hC";
//===========================================================================================new - end
echo "\n[$resource_id] [$dwca_file] [".$task."]\n";

// /* //main operation
$func = new DwCA_Utility($resource_id, $dwca_file, $params);
if(in_array($task, array('gen_hC_using_pID', 'gen_hC_using_ancestry', 'gen_hC_using_pID_and_ancestry'))) {

    if($resource_type == 'legacy_dwca') { //18Nov2026 per Jen: https://github.com/EOL/ContentImport/issues/54#issue-6377390153
        $excluded_rowtypes = array();
        // media, agent, and vernacular name files can be discarded.
        $excluded_rowtypes[] = 'http://eol.org/schema/media/document';
        $excluded_rowtypes[] = 'http://eol.org/schema/agent/agent';
        $excluded_rowtypes[] = 'http://rs.gbif.org/terms/1.0/vernacularname';
        $params['excluded_rowtypes'] = $excluded_rowtypes;
    }

    $ret = $func->convert_archive_by_adding_higherClassification($params);
    if($ret) Functions::finalize_dwca_resource($resource_id, false, true);
}
else {
    $func->convert_archive(); //this is same as above; just doesn't generate higherClassification
    Functions::finalize_dwca_resource($resource_id, false, true);
}
unset($func);
// */

/* //utility - useful when generating higherClassification
// $dwca_file = WEB_ROOT."/applications/content_server/resources/dwca-phasmida-v10-with-higherClassification.tar.gz"; //debug -> if you want to supply a diff. dwca
$func = new DwCA_Utility(NULL, $dwca_file);
$func->count_records_in_dwca();
unset($func);
*/

/* utility - useful when generating higherClassification
require_library('connectors/DWCADiagnoseAPI');
$func = new DWCADiagnoseAPI();
$undefined_parents = $func->check_if_all_parents_have_entries($resource_id, false); //true means output will write to text file
echo "\nTotal undefined parents:" . count($undefined_parents);
*/

$elapsed_time_sec = time_elapsed() - $timestart;
echo "\n\n";
echo "\n elapsed time = " . $elapsed_time_sec/60 . " minutes";
echo "\n elapsed time = " . $elapsed_time_sec/60/60 . " hours";
echo "\n Done processing.\n";
?>