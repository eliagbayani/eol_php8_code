<?php
namespace php_active_record;
/* (Dec 9, 2026) One-time tidy-up, for a server that ran analyze_MoF before Dec 7, 2026 (e.g. eol-archive).
Until then analyze_MoF wrote all its reports into one shared folder, [CONTENT_RESOURCE_LOCAL_PATH]/neo4j_analyzed/.
Since b29b552e it writes each dataset's reports into the dataset's own folder (AnalyzeMoF_API::analyzed_folder()):
    TB_dwca:     TB_files/{dataset}_TraitBank/neo4j_analyzed/                   e.g. 23072529_Algae_finale_analyzed_*
    legacy_dwca: TB_files_from_DwCA/{name}_TraitBank/neo4j_analyzed/            e.g. WoRMS-with-hC_neo4j_1_eolID_analyzed_*
This script moves the old reports out of the shared folder into those folders, using the same analyzed_folder().

    php update_resources/connectors/move_old_neo4j_analyzed.php                     -> dry run: lists file -> folder, moves nothing
    php update_resources/connectors/move_old_neo4j_analyzed.php _ '{"move": 1}'    -> moves them

- A file's resource_id is the part of its name before "_analyzed_" (or before "_references_DOI_", "_debug_", "_deleted_rows_", "_warning_rows_").
  A file whose resource_id can't be found is left where it is, and listed.
- It never overwrites: a file whose name already exists in the target folder is left where it is, and listed.
- The shared folder is removed only if it ends up empty.
- Run the dry run first and look at the folders: a Zenodo dataset (TB_dwca) is recognised only when its TB_files/{dataset}/ or
  TB_files/{dataset}_TraitBank/ folder exists; otherwise it would go to TB_files_from_DwCA/ as a legacy one.
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
require_library('connectors/AnalyzeMoF_API');

$param = json_decode((string) @$argv[2], true);
$move = !empty($param['move']);
$old = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . '/neo4j_analyzed';
echo "\n" . ($move ? "MOVING" : "DRY RUN (nothing is moved; add _ '{\"move\": 1}' to move)") . "\nShared folder: [$old]\n";
if(!is_dir($old)) exit("\nThe shared folder doesn't exist: nothing to move.\n\n");

$per_folder = array(); $skipped = array(); $moved = 0; $files = 0;
foreach(scandir($old) as $name) {
    if($name == '.' || $name == '..' || !is_file("$old/$name")) continue;
    $files++;
    $resource_id = false;
    foreach(array('_analyzed_', '_references_DOI_', '_debug_', '_deleted_rows_', '_warning_rows_') as $marker) {
        if(($p = strpos($name, $marker)) !== false) { $resource_id = substr($name, 0, $p); break; }
    }
    if(!$resource_id) { $skipped[] = "$name (no resource_id in its name)"; continue; }
    $folder = AnalyzeMoF_API::analyzed_folder($resource_id);
    if(file_exists("$folder/$name")) { $skipped[] = "$name (already in $folder/)"; continue; }
    @$per_folder[$folder][] = $name;
    if($move) {
        if(!is_dir($folder)) mkdir($folder, 0775, true);
        if(rename("$old/$name", "$folder/$name")) $moved++;
        else $skipped[] = "$name (could not be moved to $folder/)";
    }
}
ksort($per_folder);
foreach($per_folder as $folder => $names) {
    echo "\n[$folder] " . count($names) . " file(s)" . (is_dir($folder) ? "" : ($move ? "" : "  (new folder)"));
    foreach($names as $n) echo "\n    $n";
}
echo "\n\nFiles in the shared folder: $files; to " . count($per_folder) . " folder(s)" . ($move ? "; moved: $moved" : "") . "; left where they are: " . count($skipped);
foreach($skipped as $s) echo "\n    left: $s";
if($move) {
    $left = array_diff(scandir($old), array('.', '..'));
    if(!$left && rmdir($old)) echo "\nThe shared folder is now empty and was removed.";
    elseif($left) echo "\nThe shared folder still has " . count($left) . " item(s), so it was kept.";
}
echo "\n\n";
?>
