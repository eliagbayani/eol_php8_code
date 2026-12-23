<?php 
namespace php_active_record;
/* Maintenance of the TB References: 
Web page (status, reports, previews, changes with the maintenance tools password TERMS_MTCE_PASSWORD, Data Manager file uploads):
    http://localhost:81/eol_php8_code/applications/reference_maintenance/main.php -- runs the same tasks; every command below still works as before.
History and report files (Dec 8, 2026), in CONTENT_RESOURCE_LOCAL_PATH:
    sources_history/    the master's: backups, compare reports, dm_result, replaced citations, removed duplicates, duplicate lists, Zenodo sync logs
    unmappable_history/ the unmappable list's: backups, sync records, removed_notInDatasets records
    (unmappable_identifiers.tsv itself stays in CONTENT_RESOURCE_LOCAL_PATH; the master stays in TB_files/22776838_Sources/input_files/sources.tsv)
start Oct 23, 2026:
php do_reference_mtce.php _ '{"task": "prepare_undefined_referenceIDs_list"}'               //steps 1 & 2
    - Step 1: collects the undefined referenceIDs from the latest numbers_UndefinedRefIDs_debug_*.txt file of each dataset (older dates are deleted)
      into undefined_referenceIDs_YYYYMMDD.tsv (referenceID, concept_id). The debug files are then renamed with an x_ prefix.
      (Dec 8, 2026) The debug files are in each dataset's own debug/ folder, e.g. TB_files/23072529_Algae_TraitBank/debug/ (was the resources folder).
    - Step 2: looks up each referenceID in CrossRef -> undefined_referenceIDs_YYYYMMDD_processed.tsv (referenceID, citation, status).
php do_reference_mtce.php _ '{"task": "update_References_from_UndefinedRefIDs_files"}'      //steps 3 & 4
    - Step 3: adds the referenceIDs that got a citation (status OK) to our master sources.tsv (identifier, citation). Backup made first.
    - Step 4: adds the ones with no citation to unmappable_identifiers.tsv (identifier, status, citation), for the Data Manager to fill in by hand.
php do_reference_mtce.php _ '{"task": "refresh_unmappable_identifiers_usingMaster"}'        //step 5
    - Removes from unmappable_identifiers.tsv the identifiers that now have a citation in our master sources.tsv.
php do_reference_mtce.php _ '{"task": "refresh_unmappable_identifiers_usingItself"}'        //step 5.1
    - Downloads unmappable_identifiers.tsv from the private GitHub repo EOL/unmappable_reference_identifiers (needs GITHUB_TOKEN).
      Stops, and explains the difference, if it isn't identical to our local copy. Otherwise the citations the Data Manager typed in
      (citation column) are added to our master sources.tsv, and those identifiers are removed from unmappable_identifiers.tsv.
php do_reference_mtce.php _ '{"task": "refresh_unmappable_identifiers_usingDatasets"}'      //step 5.2
    - Removes from unmappable_identifiers.tsv the identifiers no longer cited in any TraitBank dataset on Zenodo (except Terms, References, DH):
      in the referenceID or source column of its traits file, or of its taxon file (e.g. Kubitzki has source in taxon.tsv). Uses our downloaded copies; stops and removes nothing if any copy is missing or older than
      Zenodo's latest version (prints the re-download commands). Backup and a record of the removed rows are saved.
    Steps 2, 3 & 4 use the newest undefined_referenceIDs_YYYYMMDD.tsv (step 1 makes today's); to use another one, add e.g.
      "basename": "undefined_referenceIDs_20261106"

php do_reference_mtce.php _ '{"task": "sync_unmappable_identifiers_with_datasets", "dry_run_YN": 1}'   //ONE STEP instead of steps 1-5.2, preview only: changes nothing
php do_reference_mtce.php _ '{"task": "sync_unmappable_identifiers_with_datasets"}'
php do_reference_mtce.php _ '{"task": "sync_unmappable_identifiers_with_datasets", "crossref_YN": 1}'
    - Reads the referenceID and source columns of all TraitBank datasets directly (our downloaded copies; no conversion needed first) and makes
      unmappable_identifiers.tsv = the cited IDs our master sources.tsv doesn't have:
        adds the cited IDs not in the master and not on the list yet (status "Not in master", blank citation, for the Data Manager);
        removes the IDs now in the master, and those no dataset cites any more.
    - Optional "crossref_YN": 1 -> the new IDs are looked up in CrossRef first: those found are added to the master (backup first; then upload it
      to Zenodo when ready), the rest go to the list with CrossRef's status (e.g. "Not a DOI").
    - Stops and changes nothing if any copy is missing or older than Zenodo's latest version (prints the re-download commands).
      Backup and a record of every added/removed row are saved (unmappable_history/unmappable_identifiers_sync_<date>.tsv); the list is copied to the GitHub folder.

php do_reference_mtce.php _ '{"task": "utility_report_duplicate_identifiers_from_master"}'  //Utility : step 6
    - Report only, changes nothing: lists the identifiers that appear more than once in our master sources.tsv
      -> sources_history/sources_duplicate_identifiers_YYYYMMDD.tsv, sorted by identifier.
php do_reference_mtce.php _ '{"task": "compare_master_with_zenodo"}'                        //Utility: is our master the same as Zenodo's?
    - Report only, changes nothing: compares our local master sources.tsv with the one in Zenodo's latest version.
      Shows both versions (record IDs) and both md5s. If the files aren't identical, Zenodo's file is downloaded to a temp file and
      compared row by row: rows only in our master, rows only on Zenodo, identifiers whose citation differs
      -> sources_history/sources_22776838_compare_zenodo_record<N>_<date>.tsv

php do_reference_mtce.php _ '{"task": "merge_zenodo_references"}'                           //merge Zenodo's new copy of sources.tsv into our local master
    - A Zenodo download keeps our master and saves Zenodo's copy beside the folder (references_from_zenodo_record<N>.tsv).
      This adds the identifiers only Zenodo has to our master (backup made first). Different citations for the same identifier are not
      changed, but listed in a conflicts TSV for review. Zenodo's copy is then renamed ..._merged so it isn't suggested again.

php do_reference_mtce.php _ '{"task": "sync_zenodo_references", "dry_run_YN": 1}'           //sync merge, preview only: changes nothing
php do_reference_mtce.php _ '{"task": "sync_zenodo_references"}'                            //sync merge: use this when the data managers edit or delete references on Zenodo
    - Like merge_zenodo_references, but compares 3 copies: the Zenodo version we last synced with (the base, kept beside the folder as
      references_zenodo_base_record<N>.tsv), Zenodo's new copy, and our master. So it also applies Zenodo's DELETIONS and CHANGED citations:
      rows deleted on Zenodo are removed from our master, changed citations replace ours, new rows are added, and our own additions are kept.
      Backup made first; a log of every added/removed row is saved (sources_history/sources_22776838_zenodo_sync_<date>.tsv). Zenodo's copy then becomes the new base.
php do_reference_mtce.php _ '{"task": "set_zenodo_base_references"}'                        //one-time setup of the sync merge
    - Makes the newest downloaded Zenodo copy the base, only if it has nothing our master doesn't have. After a publish by upload_file_toZenodo,
      the published file becomes the base automatically.
php do_reference_mtce.php _ '{"task": "upload_file_toZenodo", "concept_id": "22776838"}'                  //upload our local master as a new version on Zenodo: draft only, for review
    - Creates a new version of the dataset on Zenodo with our local file (default: sources.tsv for References); other files are kept.
      (Dec 7, 2026) sources.tsv is zipped first and uploaded as sources.tsv.zip; the plain sources.tsv (and references.tsv, its old name)
      is removed from the new version. A download unzips it back to sources.tsv, so our local master stays sources.tsv.
      (Dec 11, 2026) now gzipped, as sources.tsv.gz (the same file as in the unmappables repo); the older sources.tsv.zip is removed
      from the new version too. Older versions with sources.tsv.zip are still read.
      (Dec 24, 2026) Every file is gzipped, under its new name (the Data Managers' convention: lower case, singular): our master as
      source.tsv.gz (sources.tsv.gz leaves the new version; our local master stays sources.tsv), any other file by zenodo_upload_name(),
      e.g. "file": "traits" -> trait.tsv.gz (the latest version's traits.tsv, Traits.tsv.gz, ... leave the new version).
      Stops at a draft, to be reviewed and published on Zenodo. Optional: "file": "traits", "version": "2026-10-28",
      "dry_run_YN": 1 (only says what would be done on Zenodo: the files it would add and remove; nothing is changed).
      Stops and uploads nothing if Zenodo has changes we don't have yet (an unmerged Zenodo copy, or a newer version than our download).
      The new version's description gets "-(auto uploaded by References Maintenance MM-DD-YYYY)-" at the bottom (earlier such lines are kept).
php do_reference_mtce.php _ '{"task": "upload_file_toZenodo", "concept_id": "22776838", "publish": 1}'    //same, but publish now -- CANNOT be undone
    - Same as above, but publishes the new version right away. A published Zenodo version can never be deleted.
    - (Dec 21, 2026) When Zenodo is slow: it can make the new-version draft and still answer with an error, and its list of drafts can show
      the draft late. The upload now looks for the draft (or asks for it again) for about 2 minutes before it stops. If it stops anyway,
      Zenodo may have left an untouched draft: just run the same command again, it reuses that draft.
      (On Dec 21 the TreatmentBank citations were applied from the References Maintenance page, the upload stopped this way, and the
      master was published by running this command: record 25482241.)
      On the page, a file applied with "publish" whose upload stopped now shows in red ("Applied to our master, but NOT published on Zenodo")
      with the reason; [Publish our master to Zenodo] then publishes it. The page saves the log of each change in Reference_maintenance/logs/.

unmappable_file="/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/unmappable_identifiers_oct28_2026.tsv"
unmappable_file="/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/mapping_nov6_2026.tsv"
php do_reference_mtce.php _ '{"task": "update_master_references_with_datamanager_supplied_file_of_unmappable_identifiers", "file": "'"$unmappable_file"'", "dry_run_YN": 1}'  //preview only: changes nothing
php do_reference_mtce.php _ '{"task": "update_master_references_with_datamanager_supplied_file_of_unmappable_identifiers", "file": "'"$unmappable_file"'"}'                   //uploads a draft to Zenodo
php do_reference_mtce.php _ '{"task": "update_master_references_with_datamanager_supplied_file_of_unmappable_identifiers", "file": "'"$unmappable_file"'", "publish": 1}'     //publishes on Zenodo -- CANNOT be undone
    - "file" (required): the Data Manager's copy of unmappable_identifiers.tsv (identifier, status, citation) with the citations typed in. The old column name full_reference is also accepted.
      A 2-column file (identifier, citation) is also accepted, e.g. from_Jen/references_add_template.tsv (use it with "skip_unmappable_update_YN": 1).
    - Step 1: rows with a citation are added to our master sources.tsv (backup made first); identifiers already in the master are ignored (listed).
      (Dec 1, 2026) Then the result of her file is saved, to give back to the Data Manager: sources_history/sources_22776838_dm_result_<date>.tsv, one row per
      row of her file (identifier, citation, result, note), result = added / replaced / already in the master / not changed / ignored / skipped.
      The page offers it as "[Download] for the Data Manager". Not made in a dry run.
    - Step 2: the master is copied to the GitHub folder. 
    - Step 3: the master is uploaded to Zenodo (same as upload_file_toZenodo, with its safety checks).
      Optional "no_upload_YN": 1 -> step 3 is not done (no Zenodo upload), e.g. when another change follows and one upload should carry both.
    - Step 4: the added identifiers are removed from our unmappable_identifiers.tsv (backup made first; a trailing '/' is ignored when matching).
      Done even if the upload stopped. 
    - Step 5: unmappable_identifiers.tsv is copied to the GitHub folder.
    - Optional "skip_unmappable_update_YN": 1 -> stops after step 3: steps 4 & 5 are not done, our unmappable_identifiers.tsv is left as is.
      e.g. for a file of new references that were never on our unmappable list. Works with "dry_run_YN" and "publish" too.
    - Optional "replace_existing_YN": 1 -> an identifier already in the master with a different citation gets the new one, in place (same row),
      only if it is on exactly one master row. Backup made first; the old and new citations are saved (sources_history/sources_22776838_replaced_citations_<date>.tsv).
      e.g. from_Jen/references_add_template.tsv: "skip_unmappable_update_YN": 1, "replace_existing_YN": 1 (run fix_duplicate_issue_in_master_references first,
      with "no_upload_YN": 1, so that one upload carries both changes).

remove_file="/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/from_Jen/references_remove_template.tsv"
php do_reference_mtce.php _ '{"task": "fix_duplicate_issue_in_master_references", "file": "'"$remove_file"'", "dry_run_YN": 1}'  //preview only: changes nothing
php do_reference_mtce.php _ '{"task": "fix_duplicate_issue_in_master_references", "file": "'"$remove_file"'"}'                   //uploads a draft to Zenodo
php do_reference_mtce.php _ '{"task": "fix_duplicate_issue_in_master_references", "file": "'"$remove_file"'", "publish": 1}'     //publishes on Zenodo -- CANNOT be undone
    - "file" (required): the Data Manager's list of master rows to delete (identifier, citation, master_row), e.g. picked from the duplicates report.
    - Step 1: a master row is deleted only if its identifier and citation match exactly, at row master_row (header = row 1). If master_row is blank,
      the identifier + citation match is enough. Rows that don't match are skipped and listed. Backup made first; the deleted rows are saved
      (sources_history/sources_22776838_removed_duplicates_<date>.tsv), and the identifiers still on more than one row are listed.
    - Step 2: the master is copied to the GitHub folder. Step 3: the master is uploaded to Zenodo (same as upload_file_toZenodo, with its safety checks).
      Optional "no_upload_YN": 1 -> step 3 is not done (no Zenodo upload), e.g. when another change follows and one upload should carry both.

The real sequence is now:
# 1. delete the duplicates, no upload yet
remove_file="/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/from_Jen/references_remove_template.tsv"
php do_reference_mtce.php _ '{"task": "fix_duplicate_issue_in_master_references", "file": "'"$remove_file"'", "no_upload_YN": 1}'

# 2. corrected citations + the one new reference, then ONE upload carrying both changes
add_file="/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/from_Jen/references_add_template.tsv"
php do_reference_mtce.php _ '{"task": "update_master_references_with_datamanager_supplied_file_of_unmappable_identifiers", "file": "'"$add_file"'", "skip_unmappable_update_YN": 1, "replace_existing_YN": 1, "publish": 1}'

Add "dry_run_YN": 1 to either command to preview it first. 
Leaving out "publish": 1 in step 2 stops at a draft for review on Zenodo.



Note: every time unmappable_identifiers.tsv or our master sources.tsv changes, it is also copied (the master gzipped, as source.tsv.gz; sources.tsv.gz before Dec 24, 2026) to
/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/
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
$param                     = json_decode((string)@$argv[2], true); //print_r($param); exit;
if(!is_array($param) || empty($param['task'])) {
    echo "\nERROR: the parameters aren't valid JSON with a \"task\". Got: [" . @$argv[2] . "]";
    echo "\nPut the JSON in single quotes, e.g. php do_reference_mtce.php _ '{\"task\": \"...\"}'";
    echo "\nTo use a shell variable, close the quotes around it: '{\"task\": \"...\", \"file\": \"'\"\$file\"'\"}'\n";
    exit(1);
}

require_library('connectors/ZenodoTraitBankAPI');
require_library('connectors/GenerateTB_Files_Functions');    
require_library('connectors/ReferenceMaintenanceAPI');
$func = new ReferenceMaintenanceAPI($param);
$func->start(); //main operation - update_References_from_UndefinedRefIDs_files
?>