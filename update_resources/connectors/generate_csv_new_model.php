<?php
namespace php_active_record;
/* Main starting point for generating CSV files for loading into Neo4j
======================================================================
start Oct 1, 2026:
php generate_csv_new_model.php _ '{"concept_id": "23067562" , "redownload_zip_file_YN": 1}'         -> Biochemistry and Natural Products
php generate_csv_new_model.php _ '{"task": "generate_Zenodo_TraitBank_datasets_inCSV"}'

php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets"}'
    - Refreshes our local copies of all TraitBank community datasets on Zenodo (except Terms, References, DH). A dataset is downloaded
      only if our copy is older than Zenodo's latest version, or missing. Prints a summary: up to date / refreshed / failed.
    Options: "include_Terms_YN": 1, "include_References_YN": 1 (our master sources.tsv is kept), "dry_run_YN": 1 (report only, no downloads)
php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "include_Terms_YN": 1, "include_References_YN": 1}'
php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "dry_run_YN": 1}'
php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "only": "Terms"}'
php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "only": "References"}'
php generate_csv_new_model.php _ '{"task": "refresh_all_TraitBank_datasets", "only": "Terms,References"}'
    - "only": refresh only the named datasets: Terms, References, DH, or concept_ids e.g. "23066982"; several separated by commas.
      Same check as above: downloaded only if Zenodo has a newer version (always checked fresh, no 1-day cache).

php generate_csv_new_model.php _ '{"task": "check_processed_TraitBank_datasets"}'
    - Report only, changes nothing: what each Data Managers' dataset needs (Dec 21, 2026: the loop of the Data Managers' plan, where our processed
      files are uploaded as a new version of the same dataset; see process_legacy_dwca.php upload_DMTraits_2Zenodo). Per dataset:
      up to date (Zenodo's latest version is our processed version) / upload (processed from the latest version, not uploaded: the command is shown)
      / process (the latest version isn't ours: run its Jenkins job in "03 Generate TB Files") / not processed yet.
      Uses TB_files/<concept_id>.processed_record_id (written by generate_TB_files.php). Also a button on applications/reference_maintenance/main.php.

php generate_csv_new_model.php _ '{"task": "compare_local_DH_to_zenodo"}'
php generate_csv_new_model.php _ '{"task": "compare_local_DH_to_zenodo", "file": "/path/to/a/downloaded/tbHierarchyV092.tsv"}'
    - (Dec 22, 2026) Is our local TraitBank Reference Hierarchy file, the one match_taxa_2DH reads (DHConnLib_TB::DH_FILE:
      from_Zenodo/TraitBank_Reference_Hierarchy/tbHierarchyV092.tsv), the latest version on Zenodo (concept 22776209)?
      Nothing is downloaded and nothing is changed: Zenodo's API gives each file's size and MD5 (asked fresh); ours are computed (a few seconds).
      (Dec 24, 2026) A gzipped file on Zenodo (the new convention, e.g. hierarchy.tsv.gz) is streamed and unzipped in memory, never saved,
      and compared by what it unzips to (size and MD5).
      Prints SAME or DIFFERENT (and how). "file": check another local file instead (absolute, or under the resources folder), e.g. a downloaded copy.

php generate_csv_new_model.php _ '{"task": "save_orig_input_files"}'
php generate_csv_new_model.php _ '{"task": "save_orig_input_files", "dry_run_YN": 1}'
php generate_csv_new_model.php _ '{"task": "save_orig_input_files", "only": "23073097,23066982"}'
    - (Dec 23, 2026) Each Data Managers' dataset keeps TB_files/<concept>_<name>/input_files_orig/, beside input_files/: the Data Managers'
      original files of their latest version (input_files/ holds Zenodo's latest version, which is ours once we upload a processed version).
      Byte for byte Zenodo's (MD5-checked; a .zip or .gz unzipped); TB_files/<concept_id>.orig_record_id names the record. Never deleted:
      replaced only by a newer version of theirs. The convert (do_zenodo_stuff()) keeps it up to date on every run; this task does it for all
      of them at once (or "only" some), without touching input_files/. Up to date ones are left as they are. "dry_run_YN": 1 = report only.

php generate_csv_new_model.php _ '{"concept_id": "22776577", "redownload_zip_file_YN": 0, "task": "download_only", "what": "Main:Terms file"}'
php generate_csv_new_model.php _ '{"concept_id": "22776838", "redownload_zip_file_YN": 0, "task": "download_only", "what": "Main:References"}'
======================================================================
php generate_csv_4EOLneo4j.php _ '{"resource_id": "GloBI_TraitBank_1_0",     "eol_resource_id": "R20"}'     -> 20 globi   
php generate_csv_4EOLneo4j.php _ '{"resource_id": "Wikipedia_TraitBank_1_0", "eol_resource_id": "R512"}'    -> 512 wikipedia
-> generates CSV files for import to Neo4j
======================================================================
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
// /* during development
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
$GLOBALS['ENV_DEBUG'] = true; //set to true during development
// */
ini_set('memory_limit','8096M'); //required for GloBI
$timestart = time_elapsed();

/* hash in PHP
$str = 'This is the string to be hashed.';
echo "\nmd5: [".md5($str)."]\n";
$algos = hash_algos();
foreach($algos as $algo) {
    echo "\n$algo: [".hash($algo, $str). "]";
} exit;
*/

// print_r($argv);
$params['jenkins_or_cron'] = @$argv[1]; //not needed here
$param                     = json_decode(@$argv[2], true); //print_r($param); exit;
$concept_id = @$param['concept_id'];

require_library('connectors/ZenodoTraitBankAPI');
require_library('connectors/GenerateCSV_NewModel');

if(@$param['task'] == 'generate_Zenodo_TraitBank_datasets_inCSV') {
    $func = new ZenodoTraitBankAPI();
    $func->generate_Zenodo_TraitBank_datasets_inCSV(); //single report: https://github.com/eliagbayani/EOL-connector-data-files/blob/master/EOL/TraitBank_datasets.csv
    exit("\nGenerated TraitBank datasets in TSV file.\n");
}
if(@$param['task'] == 'check_processed_TraitBank_datasets') {
    $func = new ZenodoTraitBankAPI();
    $func->param = $param;
    $func->check_processed_TraitBank_datasets();
    exit("\nDone checking the processed TraitBank datasets.\n");
}
if(@$param['task'] == 'compare_local_DH_to_zenodo') { // (Dec 22, 2026)
    $func = new ZenodoTraitBankAPI();
    $func->param = $param;
    if($func->compare_local_DH_to_zenodo() === false) { echo "\nERROR: the comparison couldn't be made (see above).\n"; exit(1); }
    exit("\nDone comparing our TraitBank Reference Hierarchy file with Zenodo's latest version.\n");
}
if(@$param['task'] == 'save_orig_input_files') { // (Dec 23, 2026)
    $func = new ZenodoTraitBankAPI();
    $func->param = $param;
    $ret = $func->save_orig_input_files_all(@$param['only'] ?: '', !empty($param['dry_run_YN']));
    if($ret === false || !empty($ret['failed'])) { echo "\nERROR: not every input_files_orig/ could be saved (see above).\n"; exit(1); }
    exit("\nDone saving the Data Managers' original files (input_files_orig/).\n");
}
if(@$param['task'] == 'refresh_all_TraitBank_datasets') {
    $func = new ZenodoTraitBankAPI();
    $func->param = $param;
    $func->refresh_all_TraitBank_datasets();
    exit("\nDone refreshing TraitBank datasets.\n");
}

$param['eol_resource_id'] = $param['concept_id'];
$func = new GenerateCSV_NewModel($param);
$func->assemble_data($concept_id);
?>