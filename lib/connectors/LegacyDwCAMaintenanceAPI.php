<?php
namespace php_active_record;
/* Library for the Legacy DwCA process: maintenance of the legacy DwCA resources on Zenodo (e.g. AmphibiaWeb, concept ID 13318109).
Called from: update_resources/connectors/process_legacy_dwca.php
Downloads go to [CONTENT_RESOURCE_LOCAL_PATH]/Legacy_DwCA_files/ (the References/TraitBank tasks use TB_files/).
Re-uses the Zenodo download code of ZenodoTraitBankAPI.
Tasks:
- download_file_from_zenodo: see process_legacy_dwca.php
- convert_dwca_to_new_input_files: a legacy DwCA -> TraitBank input files taxon.tsv, trait.tsv and source.tsv, the same kind of files as the
  Zenodo TraitBank datasets' input_files (e.g. TB_files/22943466_Sexual_Syst_and_Char_TraitBank/input_files/). Rules in process_legacy_dwca.php.
- remove_fishbase_year_zero (Dec 3, 2026): removes FishBase's stray '0' where the year should be from the citations (reference.tab's full_reference)
  of a FishBase DwCA, e.g. fishbase.tar.gz: "Trewavas, E.0 Tilapiine ..." -> "Trewavas, E. Tilapiine ...". See remove_fishbase_year_zero().
----------------------------------------------------
*/
// convert_dwca_to_new_input_files: child MoF records (with a parentMeasurementID) that must NOT become a metadata column in trait.tsv.
// By short name (e.g. 'contributor') or full measurementType URI (e.g. 'http://purl.org/dc/terms/contributor').
// Default: none excluded, every child record becomes a column. Edit this list as needed.
$GLOBALS['excluded_metadata_as_columns'] = array();

// convert_dwca_to_new_input_files: the columns of the 21 Zenodo TraitBank datasets (their input_files taxon.tsv/taxon.txt and traits.tsv headers,
// as of Nov 2026), by short name. Columns of taxon.tsv / trait.tsv not in these lists are kept, and listed on screen and in the report
// as new columns introduced by the legacy DwCA. taxonID and TaxonID: both spellings are used by the datasets. Add new columns here as needed.
$GLOBALS['taxon_columns'] = array('taxonID', 'TaxonID', 'canonicalName', 'scientificName', 'parentNameUsageID', 'taxonRank', 'taxonKey', 'taxonMap',
    'taxonRemarks', 'source', 'higherClassification', 'kingdom', 'phylum', 'class', 'order', 'family', 'superfamily', 'genus');
$GLOBALS['trait_columns'] = array('measurementID', 'taxonID', 'TaxonID', 'scientificName', 'taxonKey', 'infer', 'exclude', 'measurementType',
    'measurementValue', 'measurementRemarks', 'measurementUnit', 'statisticalMethod', 'lifeStage', 'sex', 'bodyPart', 'SampleSize',
    'verbatimScientificName', 'Standard_Deviation', // Standard_Deviation: http://ncicb.nci.nih.gov/xml/owl/EVS/Thesaurus.owl#Standard_Deviation
    'source', 'referenceID', 'contributor',
    'targetTaxonID', 'targetScientificName', 'targetTaxonKey'); // (Dec 5, 2026) association rows (from association.tab): the target taxon

use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class LegacyDwCAMaintenanceAPI extends ZenodoTraitBankAPI
{
    const ASSOC_NOT_WRITTEN_COLUMNS = array('associationID', 'occurrenceID', 'targetOccurrenceID', 'associationType', 'reason'); // (Dec 10, 2026)

    function __construct($param) {
        parent::__construct();
        $this->param = $param; print_r($param);
        $this->zenodo_folder = 'Legacy_DwCA_files'; // used by zenodo_local_dir() in ZenodoTraitBankAPI
    }
    function start()
    {   // Runs the task; also returns its result.
        $task = $this->param['task'];
        // one run at a time: a second run waits here until the first one is done. Released when this function returns.
        $lock_dir = $this->zenodo_local_dir();
        if(!is_dir($lock_dir)) @mkdir($lock_dir, 0777, true);
        $lock = @fopen($lock_dir . ".legacy_dwca_mtce.lock", 'c');
        if($lock) { @chmod($lock_dir . ".legacy_dwca_mtce.lock", 0666); flock($lock, LOCK_EX); }
        $result = null;

        if($task == 'download_file_from_zenodo') {
            $result = self::download_file_from_zenodo();
        }
        elseif($task == 'convert_dwca_to_new_input_files') {
            $result = self::convert_dwca_to_new_input_files();
        }
        elseif($task == 'remove_fishbase_year_zero') {
            $result = self::remove_fishbase_year_zero();
        }
        elseif($task == 'upload_dwcaTraits_2Zenodo') { // (Dec 14, 2026)
            $result = self::upload_dwcaTraits_2Zenodo();
        }
        elseif($task == 'upload_DMTraits_2Zenodo') { // (Dec 21, 2026) a Data Managers' dataset's processed files, as a new version of that dataset
            $result = self::upload_DMTraits_2Zenodo();
        }
        elseif($task == 'upload_pre_dwcaTraits_2Zenodo') { // (Dec 29, 2026) step 6.1: the transformed DwCA (e.g. Brazilian_Flora_TraitBank_1_0.tar.gz) -> the eol_for_traitbank community
            $result = self::upload_pre_dwcaTraits_2Zenodo();
        }
        else echo "\nERROR: Unknown task [$task].\n";

        if($lock) { flock($lock, LOCK_UN); fclose($lock); }
        return $result;
    }
    const ZENODO_KEYWORD = parent::DWCA_KEYWORD;    // (Dec 14, 2026) 'TraitBank from DwCA': every Zenodo record made from a legacy DwCA has it (group 'from_dwca')
    const ZENODO_COMMUNITY = 'traitbank';           // https://zenodo.org/communities/traitbank/
    const ZENODO_TOOL = 'TraitBank DwCA Maintenance'; // (Dec 14, 2026) in the description's last line: -(auto uploaded by TraitBank DwCA Maintenance MM-DD-YYYY)-
    const PRE_ZENODO_KEYWORD   = 'DwCA for TraitBank'; // (Dec 29, 2026) step 6.1: every Zenodo record of a transformed DwCA (upload_pre_dwcaTraits_2Zenodo()) has it
    const PRE_ZENODO_COMMUNITY = 'eol_for_traitbank';  // https://zenodo.org/communities/eol_for_traitbank/
    function upload_dwcaTraits_2Zenodo()
    {   /* (Dec 14, 2026) uploads TB_files_from_DwCA/[folder]/input_files/taxon.tsv and trait.tsv (not source.tsv) to Zenodo:
             "name": a NEW record in the traitbank community, e.g. "FishBase" -> title "FishBase (TraitBank from DwCA)";
             "concept_id": a new version of that record.
           (Dec 24, 2026) always gzipped, with the new names: taxon.tsv.gz, trait.tsv.gz and checksums.sha256 (a folder converted before has
           Taxon.tsv/Traits.tsv: found too, find_data_file()). Checks 1-3: see prepare_zenodo_upload_files(), create_new_zenodo_record(),
           upload_new_version_to_zenodo(). Stops at a draft unless "publish": 1. "dry_run": 1 makes and checks the files, uploads nothing.
           A new version's description gets the new file names (legacy_description_new_names()).
           (Dec 29, 2026) Once the step 6.1 record of the transformed DwCA is published (its concept ID in [folder].pre_zenodo_concept_id, see
           upload_pre_dwcaTraits_2Zenodo()), it is linked: a second isDerivedFrom and the line "Made from the transformed DwCA: ...", on a new
           record and, when it doesn't have them yet, on a new version. The new-record part is shared with step 6.1: legacy_new_record_flow(). */
        $folder  = trim((string) @$this->param['folder']);
        $name    = trim((string) @$this->param['name']);
        $concept = trim((string) @$this->param['concept_id']);
        $publish = !empty($this->param['publish']);
        $dry_run = !empty($this->param['dry_run']);
        if(!preg_match('/^[A-Za-z0-9_\-]+$/', $folder)) exit("\nERROR: Missing or invalid \"folder\", e.g. \"folder\": \"FishBase_TraitBank\" (in TB_files_from_DwCA/).\n");
        if(($name === '') == ($concept === '')) exit("\nERROR: Give exactly one of \"name\" (a new Zenodo record, e.g. \"name\": \"FishBase\") or \"concept_id\" (a new version of an existing record).\n");
        if($concept !== '' && !preg_match('/^\d+$/', $concept)) exit("\nERROR: Invalid \"concept_id\" [$concept].\n");
        $base = CONTENT_RESOURCE_LOCAL_PATH . "TB_files_from_DwCA/$folder";
        $files = array(); // name on Zenodo (unzipped) => local path; source.tsv is not uploaded
        foreach(array('taxon', 'trait') as $kind) $files["$kind.tsv"] = "$base/input_files/" . (self::find_data_file("$base/input_files", $kind) ?? "$kind.tsv"); // (Dec 24, 2026) also Taxon.tsv, Traits.tsv
        foreach($files as $f) if(!is_file($f) || filesize($f) == 0) exit("\nERROR: No file, or empty file [$f]. Run convert_dwca_to_new_input_files first.\n");
        // (Dec 21, 2026) both saved beside [folder], not in it: the convert empties [folder] (FishBase's zenodo.concept_id was lost that way).
        // An old copy inside [folder] is moved out.
        $concept_file = "$base.zenodo_concept_id"; // this folder's Zenodo record, saved when it is created, e.g. TB_files_from_DwCA/FishBase_TraitBank.zenodo_concept_id
        $draft_file   = "$base.zenodo_draft_id";   // a new record's draft, not published yet
        foreach(array($concept_file => "$base/zenodo.concept_id", $draft_file => "$base/zenodo.draft_id") as $new => $old) if(!is_file($new) && is_file($old)) @rename($old, $new);
        $saved = is_file($concept_file) ? trim(file_get_contents($concept_file)) : '';
        $draft_id = is_file($draft_file) ? trim(file_get_contents($draft_file)) : '';
        // (Dec 21, 2026) no second record: the community may have it already, e.g. "FishBase (TraitBank from DwCA)" when the saved concept ID is gone
        if($name !== '' && $saved === '' && $draft_id === '') {
            $found = $this->find_from_dwca_record("$name (TraitBank from DwCA)");
            if($found === false) exit("\nERROR: Cannot check the traitbank community for an existing \"$name (TraitBank from DwCA)\" record; try again later. Nothing was uploaded.\n");
            if($found !== '') { file_put_contents($concept_file, $found . "\n"); $saved = $found; }
        }
        if($name !== '' && $saved !== '') exit("\nERROR: [$folder] already has a Zenodo record, concept ID $saved (saved in [$concept_file]). For a new version, use \"concept_id\": \"$saved\" instead of \"name\".\n");
        if($concept !== '' && $saved !== '' && $saved !== $concept) exit("\nERROR: [$folder]'s Zenodo record is concept ID $saved, not $concept.\n");

        // (Dec 29, 2026) the step 6.1 record of the transformed DwCA this folder was converted from, once published: linked as isDerivedFrom
        $pre_doi = $this->pre_dwca_doi($base);
        // a new record: its metadata first, so a missing setting stops the run before the files are made
        if($name !== '' && !($metadata = self::legacy_zenodo_metadata($name, array('made_from_doi' => $pre_doi)))) exit("\nNothing was uploaded.\n");
        // (Dec 14, 2026) a new version: first compare our files with the published ones, by the latest version's checksums.sha256
        // (no data file is downloaded). If nothing changed, nothing is gzipped or uploaded.
        if($concept !== '') {
            if(!($latest = $this->get_zenodo_info_using_conceptID($concept, 0))) exit("\nERROR: Cannot get the latest version of [$concept].\n");
            echo "\nLatest published version of [$concept]: record {$latest['id']}, files: [" . implode('], [', array_column($latest['files'], 'key')) . "]\n";
            // guard: only a record made by this task (keyword "TraitBank from DwCA"), never e.g. the source DwCA's own record
            if(!($meta = $this->zenodo_record_metadata($concept))) exit("\nERROR: Cannot read the metadata of [$concept].\n");
            if(!in_array(self::ZENODO_KEYWORD, $meta['keywords'])) exit("\nERROR: [$concept] \"{$meta['title']}\" doesn't have the keyword \"" . self::ZENODO_KEYWORD . "\", so it isn't a record made by this task (is it the source DwCA's record?). Nothing was uploaded.\n");
            if(($cmp = $this->compare_with_published_checksums($latest, $files, $as)) !== false) {
                echo "Compared with its checksums.sha256 (SHA-256 of the decompressed files):\n";
                foreach($cmp as $n => $how) echo "  $n: " . ($how == 'unchanged' ? "unchanged" : ($how == 'changed' ? "CHANGED" : "new (not in the published checksums.sha256)"))
                                                  . (isset($as[$n]) ? " (published as [{$as[$n]}])" : '') . "\n";
                // the same files, and the latest version has exactly the files this upload would have (Dec 24, 2026: always gzipped, the new
                // names; a version with Taxon.tsv.gz etc. is not the same set: it gets the new names) -> nothing to do
                $want = array_merge(array_map(fn($n) => "$n.gz", array_keys($files)), array('checksums.sha256'));
                $have = array_column($latest['files'], 'key');
                $same_set = !array_diff($have, $want) && !array_diff($want, $have);
                if(!array_diff($cmp, array('unchanged')) && $same_set) {
                    echo "\nZenodo's latest version (record {$latest['id']}) already has these exact files. Nothing was uploaded.\n";
                    $this->last_upload_status = 'unchanged';
                    return array('unchanged' => true);
                }
                if(!array_diff($cmp, array('unchanged'))) echo "The data is unchanged, but the latest version's files have the old names: a new version with the new names is made.\n";
            }
            else echo "The latest version has no checksums.sha256: compared by MD5 after the files are prepared.\n";
        }
        echo "\nFiles of [$folder]:\n";
        $work = "$base/zenodo_upload";
        if(!($uploads = $this->prepare_zenodo_upload_files($files, $work))) exit("\nERROR: The files could not be prepared. Nothing was uploaded.\n");
        if($name !== '') $metadata['description'] = self::finish_zenodo_description($metadata['description'], array_keys($uploads));
        $opts = array('publish' => $publish, 'dry_run' => $dry_run, 'tool' => self::ZENODO_TOOL);
        // (Dec 16, 2026) a new version of a record made before the "generated by EOL" line: the line is added to its description
        // (Dec 24, 2026) and the description names the new files (legacy_description_new_names())
        // (Dec 29, 2026) and, once the step 6.1 record is published, the link to it (the line and isDerivedFrom), when it doesn't have it yet
        if($concept !== '') {
            $opts['description_filter'] = fn($d) => self::add_made_from_line(self::add_generated_by_eol_line(self::legacy_description_new_names($d, array_keys($uploads)), preg_replace('/ \(TraitBank from DwCA\)$/', '', $meta['title'])), $pre_doi);
            if($pre_doi !== '') $opts['add_related_identifiers'] = array(self::is_derived_from($pre_doi));
        }
        if($name !== '') // a new record: (Dec 29, 2026) the code shared with step 6.1
            return $this->legacy_new_record_flow($uploads, $metadata, array('label' => $folder, 'draft_file' => $draft_file, 'concept_file' => $concept_file,
                'publish' => $publish, 'dry_run' => $dry_run, 'work' => $work,
                'community' => self::ZENODO_COMMUNITY, // a new record's draft is put in the traitbank community, and submitted to it to publish
                'message' => "<p>" . htmlspecialchars("taxon.tsv and trait.tsv converted from the $name DwCA") . " (keyword: " . self::ZENODO_KEYWORD . ").</p>",
                'next' => fn($cid) => self::say_next_command($cid, $folder, $concept_file)));
        // a new version: the files of the latest version that aren't in this upload are removed (e.g. taxon.tsv when it is now taxon.tsv.gz)
        $remove = array_values(array_diff(array_column($latest['files'], 'key'), array_keys($uploads)));
        if($remove) echo "Not in this upload, removed from the new version: [" . implode('], [', $remove) . "]\n";
        $names = array_keys($uploads); $first = array_shift($names);
        $also = array(); foreach($names as $n) $also[] = $uploads[$n]; // each under its basename, which is its name on Zenodo
        $ret = $this->upload_new_version_to_zenodo($concept, $uploads[$first], $opts + array('filename' => $first, 'also_files' => $also, 'remove_files' => $remove));
        if(!$ret && $this->last_upload_status == 'unchanged') $ret = array('unchanged' => true);
        if($ret && $this->last_upload_status != 'error') self::remove_work_folder($work); // kept after a failure, for checking
        return $ret;
    }
    private function legacy_new_record_flow($uploads, $metadata, $c)
    {   /* (Dec 29, 2026, moved here unchanged from upload_dwcaTraits_2Zenodo()) a NEW Zenodo record, shared by step 8 (upload_dwcaTraits_2Zenodo())
           and step 6.1 (upload_pre_dwcaTraits_2Zenodo()). $uploads: name on Zenodo => local path; $metadata: the new record's (legacy_zenodo_metadata()).
           $c: 'label' (the folder or file, in messages), 'draft_file', 'concept_file', 'publish', 'dry_run', 'work' (the prepared files' folder,
               removed at the end; '' if none), 'community', 'message' (sent when the draft is submitted to the community), 'next' (fn($concept_id):
               says the command for a new version).
           A draft of an earlier run ([draft_file]) is reused: gone from Zenodo -> a new one is made; published (e.g. by hand) -> its concept ID
           is saved; other files -> stop; submitted, waiting for a curator -> nothing; else its metadata is made again, it is put in the
           community and, with "publish", submitted. Otherwise a dry run says what would be made, or create_new_zenodo_record() makes the
           draft (and submits it with "publish"). */
        $label = $c['label']; $draft_file = $c['draft_file']; $concept_file = $c['concept_file'];
        $publish = !empty($c['publish']); $dry_run = !empty($c['dry_run']); $work = (string) $c['work'];
        $draft_id = is_file($draft_file) ? trim(file_get_contents($draft_file)) : '';
        $opts = array('publish' => $publish, 'dry_run' => $dry_run, 'tool' => self::ZENODO_TOOL);
        $new_opts = array('community' => $c['community'], 'message' => $c['message']);

        if($draft_id !== '' && !$dry_run) { // an earlier run left the new record as a draft
            $st = $this->zenodo_draft_status($draft_id, $uploads);
            if($st === null) exit("\nERROR: Cannot check the draft $draft_id of an earlier run on Zenodo now (see above). Nothing was changed: the draft is kept in [$draft_file]. Run again later.\n"); // (Dec 30, 2026) never a second draft because Zenodo didn't answer
            if(!$st) {
                echo "The draft $draft_id of an earlier run is gone from Zenodo: a new draft is made.\n"; @unlink($draft_file);
            }
            elseif($st['submitted']) { // published on Zenodo by hand
                file_put_contents($concept_file, $st['concept_id'] . "\n"); @unlink($draft_file);
                exit("\n[$label]'s record was published on Zenodo (concept ID {$st['concept_id']}), saved in [$concept_file]. For a new version, use \"concept_id\": \"{$st['concept_id']}\" instead of \"name\".\n");
            }
            elseif(!$st['same']) exit("\nERROR: [$label] has an unpublished draft from an earlier run, with other files than now: {$st['url']}\nDelete it on Zenodo (and the file [$draft_file]), then run again.\n");
            // its metadata is made again from the current settings and source record (e.g. fields added since it was made)
            elseif(($rv = $this->zenodo_draft_review($draft_id)) && ($rv['status'] ?? '') === 'submitted') {
                echo "\nThe draft was submitted to the community and waits for a curator to accept it; nothing changed: {$st['url']}\n"; self::remove_work_folder($work); return array('submitted' => true);
            }
            elseif(!$this->update_zenodo_draft_metadata($draft_id, $metadata)) exit("\nThe draft was not changed: {$st['url']}\n");
            elseif(!$this->attach_zenodo_draft_community($draft_id, $c['community'])) exit("\nPick the community by hand on the draft page: {$st['url']}\n");
            elseif(!$publish) { echo "\nThe draft of an earlier run already has these exact files; its metadata was updated. Not published: {$st['url']}\nRun again with \"publish\": 1 to publish it.\n"; self::remove_work_folder($work); return array('draft_id' => $draft_id); }
            else {
                echo "The draft's metadata was updated.\n";
                $ret = $this->publish_zenodo_draft($draft_id, $st['concept_id'], $st['md5s'], $new_opts);
                if($ret && empty($ret['published'])) { echo "\nThe draft stays in [$draft_file] until it is accepted; a later run notices it is published.\n"; return $ret; }
                if($ret) { file_put_contents($concept_file, $st['concept_id'] . "\n"); @unlink($draft_file); ($c['next'])($st['concept_id']); }
                if($ret && $this->last_upload_status != 'error') self::remove_work_folder($work);
                return $ret;
            }
        }
        if($dry_run) {
            if($draft_id !== '') echo "\nNOTE: [$label] already has a draft from an earlier run (ID $draft_id, see [$draft_file]): a run without \"dry_run\" "
                                    . ($publish ? "publishes that draft" : "reuses it") . " if its files are these same files, and makes no new record. Its metadata is replaced with the one below.\n";
            echo "\nDRY RUN, nothing was changed on Zenodo. " . ($draft_id !== '' ? "Without a draft, a" : "A") . " run without \"dry_run\" would make a new record (draft" . ($publish ? ", then PUBLISH it" : ", not published") . ") with:\n";
            foreach($uploads as $n => $p) echo "  - $n (" . number_format(filesize($p)) . " bytes)\n";
            echo "  - metadata: " . json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
            self::remove_work_folder($work);
            return array('dry_run' => true);
        }
        $ret = $this->create_new_zenodo_record($uploads, $metadata, $opts + $new_opts);
        if($ret && !$ret['published']) { // a draft: the next run with "name" and "publish": 1 publishes it
            file_put_contents($draft_file, $ret['draft_id'] . "\n");
            echo "\nDraft ID saved in [$draft_file]. " . (!empty($ret['submitted']) ? "It was submitted to the community; a later run notices once a curator has accepted it (published).\n"
                                                                                      : "To publish it after review, run the same command with \"publish\": 1 (or publish it on Zenodo).\n");
        }
        elseif($ret && $ret['concept_id'] !== '') { file_put_contents($concept_file, $ret['concept_id'] . "\n"); ($c['next'])($ret['concept_id']); }
        if($ret && $this->last_upload_status != 'error') self::remove_work_folder($work); // kept after a failure, for checking
        return $ret;
    }
    function upload_pre_dwcaTraits_2Zenodo()
    {   /* (Dec 29, 2026) step 6.1 of a legacy DwCA's job: uploads the transformed DwCA that its step 6 makes, "source_file" in
           CONTENT_RESOURCE_LOCAL_PATH (e.g. Brazilian_Flora_TraitBank_1_0.tar.gz: with higherClassification, eolIDs and analyze_MoF's checks; what
           step 7 converts), to Zenodo, in the eol_for_traitbank community. Like step 8 (upload_dwcaTraits_2Zenodo()), with its code:
             "name": a NEW record, title "[name] (DwCA for TraitBank)", keyword "DwCA for TraitBank"; creators, license, contributors and "About
                     the source DwCA" from the source DwCA's record ("source_concept_id", e.g. 13321077), isDerivedFrom it (legacy_zenodo_metadata());
                     a draft, or with "publish": 1 submitted to the community (legacy_new_record_flow())
             "concept_id": a new version of that record: only of a record with that keyword (never e.g. the source DwCA's own record) whose
                     latest version has a file of the same name
             "dry_run": 1 checks, changes nothing on Zenodo.
           The file is uploaded as is, under its own name: it is compressed already, so it isn't gzipped again and has no checksums.sha256.
           Check 1 (check_dwca_tarball()): gzip -t, and the archive lists a meta.xml; checks 2 and 3 (Zenodo's MD5s) as step 8.
           Saved beside step 8's files, under the folder name steps 7 and 8 use (legacy_dwca_base_name()): TB_files_from_DwCA/[folder].pre_zenodo_draft_id,
           then [folder].pre_zenodo_concept_id, which step 8 reads to link its record to this one (pre_dwca_doi()). */
        $file_name = trim((string) @$this->param['source_file']);
        $name      = trim((string) @$this->param['name']);
        $concept   = trim((string) @$this->param['concept_id']);
        $publish   = !empty($this->param['publish']);
        $dry_run   = !empty($this->param['dry_run']);
        $eg = "e.g. \"source_file\": \"Brazilian_Flora_TraitBank_1_0.tar.gz\"";
        if($file_name === '') exit("\nERROR: Missing \"source_file\": the transformed DwCA's file name in CONTENT_RESOURCE_LOCAL_PATH (made by step 6), $eg.\n");
        if(strpos($file_name, '/') !== false || strpos($file_name, '\\') !== false) exit("\nERROR: \"source_file\" [$file_name] must be a file name only (no folder): the file in CONTENT_RESOURCE_LOCAL_PATH, $eg.\n");
        if(($base_name = self::legacy_dwca_base_name($file_name)) === null) exit("\nERROR: Invalid \"source_file\" [$file_name]: it must be a .tar.gz file whose name has only letters, digits, _ and -, $eg.\n");
        $file = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/$file_name";
        if(!is_file($file) || filesize($file) == 0) exit("\nERROR: No file, or empty file [$file]. Run step 6 first. Nothing was uploaded.\n");
        if(($name === '') == ($concept === '')) exit("\nERROR: Give exactly one of \"name\" (a new Zenodo record, e.g. \"name\": \"Brazilian Flora\") or \"concept_id\" (a new version of an existing record).\n");
        if($concept !== '' && !preg_match('/^\d+$/', $concept)) exit("\nERROR: Invalid \"concept_id\" [$concept].\n");
        $folder = "{$base_name}_TraitBank"; // as steps 7 and 8 name it, e.g. Brazilian_Flora_TraitBank
        $root = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files_from_DwCA";
        if(!is_dir($root) && !@mkdir($root, 0775, true)) exit("\nERROR: Cannot make [$root].\n");
        $concept_file = "$root/$folder.pre_zenodo_concept_id"; // the Zenodo record of this file, saved once it is published (step 8 links to it)
        $draft_file   = "$root/$folder.pre_zenodo_draft_id";   // a new record's draft, not published yet
        $saved    = is_file($concept_file) ? trim(file_get_contents($concept_file)) : '';
        $draft_id = is_file($draft_file) ? trim(file_get_contents($draft_file)) : '';
        $title = "$name (" . self::PRE_ZENODO_KEYWORD . ")";
        // no second record: the community may have it already, e.g. when the saved concept ID is gone
        if($name !== '' && $saved === '' && $draft_id === '') {
            $found = $this->find_community_record(self::PRE_ZENODO_COMMUNITY, $title);
            if($found === false) exit("\nERROR: Cannot check the " . self::PRE_ZENODO_COMMUNITY . " community for an existing \"$title\" record; try again later. Nothing was uploaded.\n");
            if($found !== '') { file_put_contents($concept_file, $found . "\n"); $saved = $found; }
        }
        if($name !== '' && $saved !== '') exit("\nERROR: [$file_name] already has a Zenodo record, concept ID $saved (saved in [$concept_file]). For a new version, use \"concept_id\": \"$saved\" instead of \"name\".\n");
        if($concept !== '' && $saved !== '' && $saved !== $concept) exit("\nERROR: [$file_name]'s Zenodo record is concept ID $saved (saved in [$concept_file]), not $concept.\n");

        // a new record: its metadata first, so a missing setting stops the run before anything else
        if($name !== '' && !($metadata = self::legacy_zenodo_metadata($name, array('pre_file' => $file_name)))) exit("\nNothing was uploaded.\n");
        if($concept !== '') { // a new version: only of a step 6.1 record of this same file
            if(!($latest = $this->get_zenodo_info_using_conceptID($concept, 0))) exit("\nERROR: Cannot get the latest version of [$concept].\n");
            $have = array_column($latest['files'], 'key');
            echo "\nLatest published version of [$concept]: record {$latest['id']}, files: [" . implode('], [', $have) . "]\n";
            if(!($meta = $this->zenodo_record_metadata($concept))) exit("\nERROR: Cannot read the metadata of [$concept].\n");
            if(!in_array(self::PRE_ZENODO_KEYWORD, $meta['keywords'])) exit("\nERROR: [$concept] \"{$meta['title']}\" doesn't have the keyword \"" . self::PRE_ZENODO_KEYWORD . "\", so it isn't a record made by this task (is it the source DwCA's record?). Nothing was uploaded.\n");
            if(!in_array($file_name, $have)) exit("\nERROR: [$concept] \"{$meta['title']}\" has no file [$file_name], so it may be another dataset's record: check \"concept_id\" and \"source_file\". Nothing was uploaded.\n");
        }
        echo "\nFile: [$file_name] " . number_format(filesize($file)) . " bytes\n";
        if(!self::check_dwca_tarball($file)) exit("\nNothing was uploaded.\n");
        $uploads = array($file_name => $file); // as is, under its own name

        if($name !== '') { // a new record: the code shared with step 8
            $metadata['description'] = self::finish_zenodo_description($metadata['description'], array_keys($uploads));
            return $this->legacy_new_record_flow($uploads, $metadata, array('label' => $file_name, 'draft_file' => $draft_file, 'concept_file' => $concept_file,
                'publish' => $publish, 'dry_run' => $dry_run, 'work' => '', 'community' => self::PRE_ZENODO_COMMUNITY,
                'message' => "<p>" . htmlspecialchars("$file_name: the $name DwCA transformed by EOL for TraitBank") . " (keyword: " . self::PRE_ZENODO_KEYWORD . ").</p>",
                'next' => fn($cid) => self::say_next_command($cid, $file_name, $concept_file, 'upload_pre_dwcaTraits_2Zenodo', 'source_file')));
        }
        // a new version: its concept ID is saved for step 8's link (checked above: a step 6.1 record of this file); the latest version's other files are removed
        if($saved === '' && !$dry_run) { file_put_contents($concept_file, $concept . "\n"); echo "Concept ID $concept saved in [$concept_file] (step 8 links to it).\n"; }
        $remove = array_values(array_diff($have, array($file_name)));
        if($remove) echo "Not in this upload, removed from the new version: [" . implode('], [', $remove) . "]\n";
        $ret = $this->upload_new_version_to_zenodo($concept, $file, array('publish' => $publish, 'dry_run' => $dry_run, 'tool' => self::ZENODO_TOOL,
                                                                          'filename' => $file_name, 'remove_files' => $remove));
        if(!$ret && $this->last_upload_status == 'unchanged') $ret = array('unchanged' => true);
        return $ret;
    }
    static function legacy_dwca_base_name($file)
    {   /* (Dec 29, 2026, from convert_dwca_to_new_input_files()) a legacy DwCA's name, for its output folder ([name]_TraitBank) and report: the file
           name without .tar.gz and without a trailing _TB_1_0 or _TraitBank_1_0, e.g. 13318109_AmphibiaWeb_TB_1_0.tar.gz -> 13318109_AmphibiaWeb,
           FishBase_TraitBank_1_0.tar.gz -> FishBase. null if $file isn't a .tar.gz whose name has only letters, digits, _ and -.
           Used by the convert (step 7) and step 6.1, so both name the same folder. */
        return preg_match('/^([A-Za-z0-9_-]+?)(?:_TB_1_0|_TraitBank_1_0)?\.tar\.gz$/', (string) $file, $m) ? $m[1] : null;
    }
    static function check_dwca_tarball($file)
    {   /* (Dec 29, 2026) step 6.1's check 1, before uploading: $file is a sound gzip file (gzip -t) and a whole tar archive that has a meta.xml
           (a DwCA). Returns true, or false (says why). */
        $base = basename($file); $out = array(); $rc = 0;
        exec("gzip -t " . escapeshellarg($file) . " 2>&1", $out, $rc);
        if($rc != 0) { echo "ERROR: check 1 failed: [$base] is not a sound gzip file: " . implode(' ', $out) . "\n"; return false; }
        $out = array(); $rc = 0;
        exec("tar -tzf " . escapeshellarg($file) . " 2>/dev/null", $out, $rc);
        if($rc != 0) { echo "ERROR: check 1 failed: [$base] is not a whole tar archive (tar -tzf failed)\n"; return false; }
        $files = array_values(array_filter(array_map(fn($p) => preg_replace('~^\./~', '', $p), $out), fn($p) => $p !== '' && substr($p, -1) !== '/'));
        if(!array_filter($files, fn($p) => basename($p) === 'meta.xml')) { echo "ERROR: check 1 failed: [$base] has no meta.xml, so it isn't a DwCA. Its files: [" . implode('], [', array_slice($files, 0, 20)) . "]\n"; return false; }
        echo "Check 1 passed: a sound .tar.gz with " . count($files) . " files, a meta.xml among them (a DwCA): [" . implode('], [', array_slice($files, 0, 20)) . "]" . (count($files) > 20 ? ", ..." : '') . "\n";
        return true;
    }
    private function find_community_record($community, $title)
    {   /* (Dec 29, 2026) the concept ID of the published record titled $title (case ignored) in the Zenodo community $community, '' if none,
           false if the community's list can't be read. Like find_from_dwca_record() for the traitbank community; a draft isn't listed. */
        $domain  = $this->api['domain'] ?? 'https://zenodo.org';
        $url     = "$domain/api/communities/" . rawurlencode($community) . "/records?q=&sort=newest&size=25&page=1"; // 25 = max page size without an access token
        $options = array('user_agent' => 'EOL-Zenodo-connector/1.0', 'timeout' => 60*3, 'download_attempts' => 2, 'download_wait_time' => 1000000); // as generate_Zenodo_TraitBank_datasets_inCSV()
        while($url) {
            $data = json_decode((string) Functions::get_remote_file($url, $options), true);
            if(!isset($data['hits']['hits'])) { echo "ERROR: Cannot get the records of the Zenodo community [$community] [$url]\n"; return false; }
            foreach($data['hits']['hits'] as $h) if(strcasecmp(trim((string) ($h['metadata']['title'] ?? '')), trim($title)) === 0) return (string) ($h['conceptrecid'] ?? '');
            $url = $data['links']['next'] ?? null;
        }
        return '';
    }
    private function pre_dwca_doi($base)
    {   /* (Dec 29, 2026) for step 8: the concept DOI of the step 6.1 record of the transformed DwCA that TB_files_from_DwCA/[folder] ($base) was
           converted from, once it is published (its concept ID in [$base].pre_zenodo_concept_id), e.g. 10.5281/zenodo.25701234; '' if none yet.
           Stops the run if that record can't be read or isn't a step 6.1 record (keyword "DwCA for TraitBank"). */
        $file = "$base.pre_zenodo_concept_id";
        if(!is_file($file)) {
            if(is_file("$base.pre_zenodo_draft_id")) echo "\nNOTE: the step 6.1 record of the transformed DwCA isn't published yet (its draft is in [$base.pre_zenodo_draft_id]), so this record "
                                                       . "doesn't link to it. Once it is published, run step 6.1 again (it then saves the concept ID): the next version of this record links to it.\n";
            return '';
        }
        $cid = trim(file_get_contents($file));
        if(!preg_match('/^\d+$/', $cid)) exit("\nERROR: [$file] should have the concept ID of the step 6.1 record, not [$cid]. Nothing was uploaded.\n");
        if(!($m = $this->zenodo_record_metadata($cid))) exit("\nERROR: Cannot read the step 6.1 record [$cid] (from [$file]) on Zenodo. Nothing was uploaded.\n");
        if(!in_array(self::PRE_ZENODO_KEYWORD, $m['keywords'])) exit("\nERROR: [$cid] \"{$m['title']}\" (from [$file]) doesn't have the keyword \"" . self::PRE_ZENODO_KEYWORD . "\", so it isn't a step 6.1 record. Nothing was uploaded.\n");
        $doi = $m['conceptdoi'] ?: "10.5281/zenodo.$cid";
        echo "\nTransformed DwCA on Zenodo (step 6.1): \"{$m['title']}\" (concept ID $cid, $doi), linked as isDerivedFrom\n";
        return $doi;
    }
    private function pre_record_source_id($pre_doi)
    {   /* (Dec 29, 2026) step 8 without "source_concept_id" (and no legacy_dwca_zenodo.tsv row with one): the source DwCA's Zenodo ID, taken from
           the step 6.1 record ($pre_doi, e.g. 10.5281/zenodo.25745290): its isDerivedFrom, e.g. 10.5281/zenodo.13321077 -> '13321077' (step 6.1
           set it from its own "source_concept_id"). '' if it has none; false (says why) if the record can't be read or names more than one. */
        if(!preg_match('~zenodo\.(\d+)$~i', $pre_doi, $mm) || !($m = $this->zenodo_record_metadata($mm[1]))) {
            echo "\nERROR: Cannot read the step 6.1 record [$pre_doi] on Zenodo, for its source DwCA.\n"; return false;
        }
        $ids = array();
        foreach($m['related_identifiers'] ?? array() as $r) {
            $id = trim((string) ($r['identifier'] ?? ''));
            if(($r['relation'] ?? '') === 'isDerivedFrom' && preg_match('~^(?:https?://(?:dx\.)?doi\.org/)?10\.5281/zenodo\.(\d+)$~i', $id, $x)) $ids[$x[1]] = 1;
        }
        $ids = array_map('strval', array_keys($ids));
        if(count($ids) > 1) { echo "\nERROR: The step 6.1 record [$pre_doi] is derived from more than one Zenodo record (" . implode(', ', $ids) . "). Give \"source_concept_id\".\n"; return false; }
        if($ids) echo "Source DwCA: from the step 6.1 record's isDerivedFrom (no \"source_concept_id\" given): {$ids[0]}\n";
        return $ids ? $ids[0] : '';
    }
    static function is_derived_from($doi)
    {   // (Dec 29, 2026) a related identifier: this record isDerivedFrom the dataset $doi (e.g. 10.5281/zenodo.13321077)
        return array('identifier' => $doi, 'relation' => 'isDerivedFrom', 'scheme' => 'doi', 'resource_type' => 'dataset');
    }
    static function made_from_line($doi)
    {   // (Dec 29, 2026) step 8's line linking to the step 6.1 record (the transformed DwCA its files were converted from)
        return "<p>Made from the transformed DwCA: <a href=\"https://doi.org/$doi\">https://doi.org/$doi</a></p>";
    }
    static function add_made_from_line($desc, $doi)
    {   /* (Dec 29, 2026) $desc with made_from_line($doi): unchanged if $doi is '' or $desc links to it already; else after the "Source DwCA: ..."
           line, or before "How to open the files", or before the "auto uploaded by" lines, or at the end. */
        if($doi === '' || stripos($desc, "doi.org/$doi") !== false) return $desc;
        $line = self::made_from_line($doi);
        if(preg_match('~<p>Source DwCA: .*?</p>~', $desc, $m, PREG_OFFSET_CAPTURE)) $at = $m[0][1] + strlen($m[0][0]);
        elseif(($i = strpos($desc, '<p><strong>How to open the files</strong></p>')) !== false) $at = $i;
        elseif(($i = strpos($desc, '<p>-(auto uploaded by <code>')) !== false) $at = $i;
        else return rtrim($desc) . "\n" . $line;
        return substr($desc, 0, $at) . "\n" . $line . "\n" . ltrim(substr($desc, $at), "\n");
    }
    const DM_FILES = array('taxon.tsv', 'trait.tsv', 'occurrence.tsv'); // (Dec 21, 2026) a processed Data Managers' dataset's files, in this order (occurrence.tsv only when there)
                                                                        // (Dec 24, 2026) their names on Zenodo (gzipped), was Taxon.tsv, Traits.tsv, Occurrences.tsv
    function upload_DMTraits_2Zenodo()
    {   /* (Dec 21, 2026) uploads a Data Managers' dataset's processed files, TB_files/[folder]/input_files/taxon.tsv, trait.tsv (and occurrence.tsv
           when there), made by its job in "03 Generate TB Files", as a NEW VERSION OF THAT SAME DATASET on Zenodo, e.g.
             {"task": "upload_DMTraits_2Zenodo", "name": "Algae", "folder": "23072529_Algae_TraitBank"}  -> a draft
             ... + "publish": 1 -> publishes the draft of the run before (not uploaded again), or uploads and publishes; + "dry_run": 1 -> changes nothing
             (Dec 27, 2026) "source_record" (the version our files were made from, e.g. 25298042) is optional: left out, it is read from
             TB_files/[concept].processed_record_id, the stamp of the job's last finished run, so the job's step 8 needs no edit per version.
           The loop (the Data Managers' plan): they publish a version -> we process it and publish the result as a new version, signed
           "-(auto uploaded by TraitBank Maintenance MM-DD-YYYY, record N)-" (N = that version) -> someone else publishes a newer version
           (e.g. Katja's improved taxon.tsv) -> the latest version isn't ours (version_is_ours()) -> we process that one -> ...
           Stops, uploading nothing, unless: the folder's number is a Data Managers' dataset (not Sources/Terms/Hierarchy, not "TraitBank from
           DwCA"); "name" is its title; the latest version isn't ours already; and (Dec 21, 2026) the pre-upload check passes, dm_preupload_check():
           "source_record" is the latest version, and our files were processed from it by a finished job run (raw copy, MD5s, stamp, files, times).
           Our version has only our files: the latest version's other files (e.g. taxon.tsv, traits.tsv)
           are removed from it. The gzip rule and checks 1-3 as upload_dwcaTraits_2Zenodo(). */
        $this->zenodo_folder = 'TB_files'; // the Data Managers' datasets (zenodo_local_dir(); this class' default is Legacy_DwCA_files)
        $folder  = trim((string) @$this->param['folder']);
        $name    = trim((string) @$this->param['name']);
        $source  = trim((string) @$this->param['source_record']);
        $publish = !empty($this->param['publish']);
        $dry_run = !empty($this->param['dry_run']);
        if(!preg_match('/^(\d+)_[^\/\\\\]+_TraitBank$/', $folder, $fm) || strpos($folder, '..') !== false) exit("\nERROR: Missing or invalid \"folder\", e.g. \"folder\": \"23072529_Algae_TraitBank\" (in TB_files/).\n");
        $concept = $fm[1];
        if($name === '') exit("\nERROR: Missing \"name\": the dataset's title on Zenodo, e.g. \"name\": \"Algae\".\n");
        $tb   = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files";
        $source_given = $source !== '';
        if(!$source_given) { // (Dec 27, 2026) optional: the version our processed files were made from, as stamped by the job's last finished run
            $source = trim((string) @file_get_contents("$tb/$concept.processed_record_id"));
            if(!preg_match('/^\d+$/', $source)) exit("\nERROR: No \"source_record\" given, and no version in [TB_files/$concept.processed_record_id] (written at the end of each successful run of the dataset's job in \"03 Generate TB Files\"). Run that job first. Nothing was uploaded.\n");
            echo "\n\"source_record\" not given: record $source, the version our processed files were made from (TB_files/$concept.processed_record_id)\n";
        }
        if(!preg_match('/^\d+$/', $source)) exit("\nERROR: Invalid \"source_record\" [$source]: the version our files were made from, e.g. \"source_record\": 25298042 (or leave it out: it is then read from [TB_files/$concept.processed_record_id]).\n");
        $base = "$tb/$folder";
        $files = array(); // name on Zenodo => local path
        foreach(self::DM_FILES as $n) // missing or empty files: see dm_preupload_check(). (Dec 24, 2026) a folder processed before has Taxon.tsv, Traits.tsv, ...
            if(($real = self::find_data_file("$base/input_files", basename($n, '.tsv'))) !== null) $files[$n] = "$base/input_files/$real";
        $draft_file = "$tb/$concept.zenodo_draft_id"; // outside [folder], which the job empties on every run

        // the dataset on Zenodo, read fresh
        if(!($latest = $this->get_zenodo_info_using_conceptID($concept, 0))) exit("\nERROR: Cannot get the latest version of [$concept] from Zenodo.\n");
        if(!($meta = $this->zenodo_record_metadata($concept))) exit("\nERROR: Cannot read the metadata of [$concept] on Zenodo.\n");
        $title = $meta['title'];
        echo "\nDataset [$concept] \"$title\": latest version record {$latest['id']}, files: [" . implode('], [', array_column($latest['files'], 'key')) . "]\n";
        $group = self::traitbank_group($concept, $meta['keywords']);
        if($group !== 'data_managers') exit("\nERROR: [$concept] \"$title\" is not one of the Data Managers' datasets (group: $group). Nothing was uploaded.\n");
        if(strcasecmp($title, $name) !== 0) exit("\nERROR: [$concept] is \"$title\", not \"$name\" (check \"folder\" and \"name\"). Nothing was uploaded.\n");
        if(($expected = $this->get_dataset_folder_name($concept, $title) . '_TraitBank') !== $folder) exit("\nERROR: [$concept] \"$title\"'s folder is [$expected], not [$folder]. Nothing was uploaded.\n");
        if((string) $meta['id'] !== (string) $latest['id']) exit("\nERROR: Zenodo gave two different latest versions of [$concept] ({$latest['id']} and {$meta['id']}); try again in a minute. Nothing was uploaded.\n");
        if(self::version_is_ours($meta['description'], $latest['id'])) {
            /* (Dec 21, 2026) finished here when our local copy isn't that version yet: our draft published on Zenodo by hand, or a publish run
               that stopped after publishing (Corals, record 25491367: Zenodo answered 504 to the download that makes our local copy that version) */
            $id = (string) $latest['id'];
            $by_hand = is_file($draft_file) && trim(file_get_contents($draft_file)) === $id;
            $local = trim((string) @file_get_contents("$tb/$concept.record_id")); $processed = trim((string) @file_get_contents("$tb/$concept.processed_record_id"));
            if($by_hand || $local !== $id || $processed !== $id) {
                $why = $by_hand ? "our draft $id was published on Zenodo (by hand)"
                                : "the latest version (record $id) is ours, but our local copy isn't that version yet (record_id " . ($local ?: 'none') . ", processed_record_id " . ($processed ?: 'none') . ")";
                if($dry_run) { echo "\nDRY RUN, nothing was changed: $why. A run without \"dry_run\" finishes it: our local copy becomes record $id.\n" . $this->zenodo_record_links($id, $concept); return array('dry_run' => true); }
                if($by_hand) @unlink($draft_file);
                echo "\n" . ucfirst($why) . ": finishing it here.\n";
                return self::dm_after_publish($concept, $title, $id, $by_hand ? $id : '');
            }
            echo "\nNothing to do: the latest version of [$concept] \"$title\" (record {$latest['id']}) is our processed version already.\n" . $this->zenodo_record_links($latest['id'], $concept);
            return array('ours' => true, 'record_id' => $latest['id']);
        }
        // (Dec 21, 2026) before anything is made or uploaded: has the latest version been processed? Every check is shown; any NO stops the run.
        if(($err = $this->dm_preupload_check($concept, $title, $folder, $latest, $source, $files, $source_given)) !== '') exit($err);

        echo "\nFiles of [$folder]:\n";
        $work = "$base/zenodo_upload";
        if(!($uploads = $this->prepare_zenodo_upload_files($files, $work))) exit("\nERROR: The files could not be prepared. Nothing was uploaded.\n");
        $remove = array_values(array_diff(array_column($latest['files'], 'key'), array_keys($uploads))); // e.g. taxon.tsv, traits.tsv, Taxon.tsv.gz: only our files in our version
        $block = self::dm_converted_lines(array_keys($files), $source) . self::zenodo_howto_block(array_keys($uploads));
        $filter = fn($d) => self::put_dm_converted_lines($d, $block);
        $draft_id = is_file($draft_file) ? trim(file_get_contents($draft_file)) : '';

        if($dry_run) {
            echo "\nDRY RUN, nothing was changed on Zenodo.\n";
            if($draft_id !== '') echo "NOTE: a draft from an earlier run is saved (ID $draft_id, [$draft_file]): a run with \"publish\": 1 publishes it if its files are these same files.\n";
            echo "Its description would keep the current text, with this before the \"auto uploaded by\" lines:\n" . trim(strip_tags(str_replace(array('</p>', '<br>'), "\n", $block))) . "\n"
               . "and at the bottom: " . strip_tags(self::auto_upload_line(self::DM_ZENODO_TOOL, 99999999)) . " (99999999 = the new version's number)\n";
        }
        elseif($draft_id !== '') { // a draft from an earlier run (e.g. the run without "publish")
            $st = $this->zenodo_draft_status($draft_id, $uploads);
            if($st === null) exit("\nERROR: Cannot check the draft $draft_id of an earlier run on Zenodo now (see above). Nothing was changed: the draft is kept in [$draft_file]. Run again later.\n"); // (Dec 30, 2026)
            if(!$st) { echo "The draft $draft_id of an earlier run is gone from Zenodo: a new one is made.\n"; @unlink($draft_file); }
            elseif($st['submitted']) { // published on Zenodo by hand
                @unlink($draft_file);
                echo "\nThe draft $draft_id of an earlier run was published on Zenodo (record {$st['record_id']}).\n";
                self::remove_work_folder($work);
                return self::dm_after_publish($concept, $title, (string) $st['record_id'], $draft_id);
            }
            elseif(!$st['same']) exit("\nERROR: the draft of an earlier run has other files than now: {$st['url']}\nDiscard it on Zenodo, delete [$draft_file], then run again. Nothing was uploaded.\n");
            elseif(!$publish) {
                echo "\nThe draft of an earlier run already has these exact files, not published: {$st['url']}\nRun again with \"publish\": 1 to publish it (nothing is uploaded again).\n";
                self::remove_work_folder($work);
                return array('draft_id' => $draft_id);
            }
            else { // publish that same draft: no upload
                echo "The draft $draft_id of an earlier run has these exact files: it is published, nothing is uploaded again.\n";
                if(!($ret = $this->publish_zenodo_draft($draft_id, $concept, $st['md5s']))) exit("\nThe draft was kept: {$st['url']}\n");
                @unlink($draft_file);
                self::remove_work_folder($work);
                return self::dm_after_publish($concept, $title, (string) $ret['record_id'], $draft_id) + $ret;
            }
        }

        // a new version: [first file] + also_files; the latest version's other files removed
        if($remove) echo "Not ours, removed from the new version: [" . implode('], [', $remove) . "]\n";
        $names = array_keys($uploads); $first = array_shift($names);
        $also = array(); foreach($names as $n) $also[] = $uploads[$n];
        $opts = array('publish' => $publish, 'dry_run' => $dry_run, 'tool' => self::DM_ZENODO_TOOL, 'sign_record' => true, 'description_filter' => $filter,
                      'filename' => $first, 'also_files' => $also, 'remove_files' => $remove);
        $ret = $this->upload_new_version_to_zenodo($concept, $uploads[$first], $opts);
        if($dry_run) { self::remove_work_folder($work); return $ret; }
        if(!$ret) exit("\nNothing was published" . ($this->last_upload_status == 'unchanged' ? " (Zenodo already has these exact files)" : '') . ". The prepared files are kept in [$work] for checking.\n");
        if(empty($ret['published'])) {
            file_put_contents($draft_file, $ret['draft_id'] . "\n");
            echo "\nDraft ID saved in [$draft_file]. Review it on Zenodo, then publish it with (nothing is uploaded again):\n"
               . "php process_legacy_dwca.php _ '{\"task\": \"upload_DMTraits_2Zenodo\", \"name\": \"" . addslashes($title) . "\", \"folder\": \"$folder\", \"publish\": 1}'\n";
            self::remove_work_folder($work);
            return $ret;
        }
        if($this->last_upload_status != 'error') self::remove_work_folder($work);
        return self::dm_after_publish($concept, $title, (string) $ret['record_id'], (string) $ret['draft_id']) + $ret;
    }
    function dm_preupload_check($concept, $title, $folder, $latest, $source, $files, $source_given = true)
    {   /* (Dec 21, 2026) run by upload_DMTraits_2Zenodo() before anything is made or uploaded: were our processed files of [$concept] made from
           Zenodo's latest version ($latest, from get_zenodo_info_using_conceptID()), by a finished run of the dataset's Jenkins job?
           Each check is printed OK or NO:
             1. "source_record" ($source) is the latest version ((Dec 27, 2026) not given: $source is read from [concept].processed_record_id,
                so this is check 4 again, and no "use source_record" hint is given)
             2. our raw copy is the latest version (TB_files/[concept].record_id) ...
             3. ... and has its files: each one there, with Zenodo's MD5 (a file unzipped or renamed after the download: only there)
             4. our processed files were made from it (TB_files/[concept].processed_record_id, written at the end of each successful job run)
             5. the processed files ($files: taxon.tsv, trait.tsv, and occurrence.tsv when there) are there, with data rows
             6. they are from a finished run: not written after that stamp (else: a job running now, or one that stopped in step 7),
                and not before the raw files were downloaded
           Returns '' when all are OK, else the message to stop with (what to do), e.g. "Run the dataset's job ... : it downloads record N first". */
        clearstatcache();
        $tb   = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files";
        $L    = (string) $latest['id'];
        $job  = "the dataset's job in \"03 Generate TB Files\"";
        $raw_dir     = "$tb/" . $this->get_dataset_folder_name($concept, $title) . "/input_files/";
        $record_file = "$tb/$concept.record_id";
        $stamp_file  = "$tb/$concept.processed_record_id";
        $raw   = is_file($record_file) ? trim(file_get_contents($record_file)) : '';
        $stamp = is_file($stamp_file) ? trim(file_get_contents($stamp_file)) : '';
        $checks = array(); // array(OK?, what was checked, what to do if not OK)
        // 1. what to do is decided at the end (it depends on the others)
        $checks[] = array((string) $source === $L, ($source_given ? "\"source_record\" $source" : "\"source_record\" (not given) $source, from [$concept.processed_record_id],")
                          . " is the latest version" . ((string) $source === $L ? '' : " (the latest is record $L)"), '');
        // 2, 3
        $checks[] = array($raw === $L, "our raw copy is record " . ($raw !== '' ? $raw : "? (no [$concept.record_id])"), "Run $job: it downloads record $L first, then processes it.");
        $t_raw = 0;
        if($raw === $L) {
            $bad = array(); $n_md5 = 0;
            foreach($latest['files'] as $f) {
                $key   = basename($f['key']);
                $local = $this->local_zenodo_file_name($concept, $key);
                if(($real = self::find_file_ci($raw_dir, $local)) === null) { $bad[] = "$local missing"; continue; }
                $t_raw = max($t_raw, filemtime($raw_dir . $real));
                if($local !== $key || !preg_match('/^md5:([0-9a-f]{32})$/i', (string) ($f['checksum'] ?? ''), $m)) continue; // nothing to compare
                if(md5_file($raw_dir . $real) !== strtolower($m[1])) $bad[] = "$real differs from Zenodo's"; else $n_md5++;
            }
            $n_all = count($latest['files']);
            $how = $n_md5 == $n_all ? "all $n_all with Zenodo's MD5" : ($n_md5 == 0 ? "all $n_all there; unzipped or renamed after the download, so no MD5 to compare"
                                                                                       : "all $n_all there; $n_md5 with Zenodo's MD5, the others unzipped or renamed after the download");
            $checks[] = array(!$bad, "our raw copy has record $L's files" . ($bad ? ": " . implode(', ', $bad) : " ($how)"),
                              "Our raw copy is not exactly record $L. Delete [TB_files/$concept.record_id], then run $job: it downloads record $L again and processes it.");
        }
        // 4
        $checks[] = array($stamp === $L, "our processed files were made from record " . ($stamp !== '' ? $stamp : "? (no [$concept.processed_record_id])"),
                          $raw === $L ? "Run $job: record $L is downloaded but not processed yet." : "Run $job: it downloads record $L first, then processes it.");
        // 5
        $rows = array(); $missing = array();
        foreach(array('taxon.tsv', 'trait.tsv') as $n) if(!isset($files[$n])) $missing[] = "$n missing";
        foreach($files as $n => $p) { $rows[$n] = self::data_rows($p); if($rows[$n] < 1) $missing[] = "$n has no data rows"; }
        $checks[] = array(!$missing, "processed files in [$folder/input_files/]: " . ($missing ? implode(', ', $missing)
                          : implode(', ', array_map(fn($n) => "$n " . number_format($rows[$n]) . " rows" . (basename($files[$n]) !== $n ? " (local [" . basename($files[$n]) . "])" : ''), array_keys($rows)))), "Run $job: it makes the processed files.");
        // 6
        if($files && $stamp !== '') {
            $times = array_map('filemtime', $files); $t_new = max($times); $t_old = min($times); $t_stamp = filemtime($stamp_file);
            $after = $t_new > $t_stamp; $before = $t_raw && $t_old < $t_raw;
            $checks[] = array(!$after && !$before, "the processed files are from a finished run: written " . date('Y-m-d H:i', $t_new) . ($after ? ", AFTER" : ", not after")
                              . " the stamp (" . date('Y-m-d H:i', $t_stamp) . ")" . ($t_raw ? ($before ? ", BEFORE" : ", after") . " the raw download (" . date('Y-m-d H:i', $t_raw) . ")" : ''),
                              $after ? "The processed files changed after the job's last finished run (a run going on now, or one that stopped in step 7). Wait for it to finish, or run $job again."
                                     : "The processed files are older than our raw copy of record $L. Run $job again.");
        }
        echo "\nPre-upload check: has the latest version of [$concept] \"$title\" been processed?\n"
           . "  Zenodo's latest version: record $L" . (!empty($latest['publication_date']) ? " (published {$latest['publication_date']})" : '')
           . ", files: " . implode(', ', array_column($latest['files'], 'key')) . "\n";
        foreach($checks as $c) echo "  " . ($c[0] ? "OK" : "NO") . "  $c[1]\n";
        $fail = array_values(array_filter(array_slice($checks, 1), fn($c) => !$c[0]));
        if(!$fail && $checks[0][0]) { echo "All checks passed: the latest version, record $L, is processed.\n"; return ''; }
        if($fail) return "\nERROR: our files are not processed from the latest version of [$concept] \"$title\", record $L. Nothing was made or uploaded.\n"
                       . "What to do: " . $fail[0][2] . ($source_given && (string) $source !== $L ? " Then use \"source_record\": $L (also in the job's step 8), or leave it out." : '') . "\n";
        return "\nERROR: \"source_record\" $source is not the latest version of [$concept] \"$title\". Nothing was made or uploaded.\n"
             . "What to do: our files are processed from the latest version, record $L: run again with \"source_record\": $L (also in the job's step 8), or leave it out.\n";
    }
    static function data_rows($path)
    {   // (Dec 21, 2026) the number of data rows of a TSV file: its lines after the header (a last line without a newline counts). 0 if unreadable.
        if(!($fh = @fopen($path, 'rb'))) return 0;
        $n = 0; $last = "\n";
        while(!feof($fh)) {
            $buf = fread($fh, 1 << 20);
            if($buf === false || $buf === '') break;
            $n += substr_count($buf, "\n"); $last = substr($buf, -1);
        }
        fclose($fh);
        if($last !== "\n") $n++;
        return max(0, $n - 1);
    }
    const DM_SEPARATOR = '<p>————————————————————————————————————————</p>'; // (Dec 21, 2026) 40 em dashes (U+2014), as in FishBase's description
    static function dm_converted_lines($file_names, $source)
    {   /* (Dec 21, 2026) our lines in a processed version's description, after a separator line (as FishBase's), e.g.
           <p>————————————————————————————————————————</p>
           <p>taxon.tsv and trait.tsv converted from record: 25298042.</p>
           <p>Source record: <a href="https://zenodo.org/records/25298042">https://zenodo.org/records/25298042</a></p>
           $file_names: our plain file names (with occurrence.tsv: "taxon.tsv, trait.tsv and occurrence.tsv converted from ..."). Starts with a newline. */
        $n = array_values($file_names);
        $list = count($n) > 2 ? implode(', ', array_slice($n, 0, -1)) . ' and ' . end($n) : implode(' and ', $n);
        $url = "https://zenodo.org/records/" . (int) $source;
        return "\n" . self::DM_SEPARATOR . "\n<p>" . htmlspecialchars($list) . " converted from record: " . (int) $source . ".</p>\n<p>Source record: <a href=\"$url\">$url</a></p>";
    }
    static function put_dm_converted_lines($desc, $block)
    {   /* (Dec 21, 2026) the description of a new processed version: the copied one, without our lines from an earlier processed version
           (the separator line right before them, "... converted from record: N.", "Source record: ...", and "How to open the files" with its
           checksums.sha256 part), then $block before the "auto uploaded by" lines at the bottom (or at the end). The "auto uploaded by" lines
           (the history) are kept, and so is a separator of the dataset's own (one not followed by our line).
           (Jan 2, 2027) "How to open the files" is removed only as our whole block: from its heading to "... reported as <code>OK</code>.</p>",
           with no other such heading in between. A shorter one of the dataset's own (TRY plant traits, since record 25577793: only the gunzip
           part, for Taxon.tsv.gz and Traits.tsv.gz) is kept. Before, the removal started at that one's heading and ran to the end of ours: both
           were removed, and the dataset's separator line was left right before ours (two separator lines in a row). */
        $dash = '(?:—|&mdash;|&#8212;|&#x2014;)'; // how Zenodo may store the em dash
        $desc = preg_replace('~\s*(?:<p>\s*' . $dash . '{10,}\s*</p>\s*)?<p>[^<]*converted from record:\s*\d+\.?\s*</p>~iu', '', (string) $desc);
        $desc = preg_replace('~\s*<p>\s*Source record:.*?</p>~is', '', $desc);
        $heading = '<p><strong>How to open the files</strong></p>';
        $desc = preg_replace('~\s*' . preg_quote($heading, '~') . '(?:(?!' . preg_quote($heading, '~') . ').)*?reported as <code>OK</code>\.</p>~s', '', $desc);
        $desc = rtrim($desc);
        if(($i = strpos($desc, '<p>-(auto uploaded by')) !== false) return rtrim(substr($desc, 0, $i)) . $block . "\n" . substr($desc, $i);
        return $desc . $block;
    }
    private function dm_after_publish($concept, $title, $record_id, $draft_id)
    {   /* (Dec 21, 2026) after our processed version $record_id of [$concept] is published: our local copy of the dataset becomes that version
           (downloaded like any new version; a .gz is unzipped), and TB_files/[concept].processed_record_id = $record_id, since our processed folder
           holds exactly these files. So the dataset shows "up to date", and References Maintenance's "local copy = Zenodo's latest" check passes. */
        if($draft_id !== '' && $record_id !== $draft_id) echo "\nWARNING: the published record is $record_id, but its \"auto uploaded by\" line names $draft_id (the draft's ID). "
                                                            . "Correct the line on Zenodo to \"record $record_id\", or the next check sees this version as not ours.\n";
        echo "\nOur local copy of [$concept] \"$title\" becomes record $record_id:\n";
        $this->zenodo_folder = 'TB_files';
        $this->get_zenodo_info_using_conceptID($concept, 0); // fresh, so do_zenodo_stuff() below doesn't use a cached older version
        echo "(If this download stops, run the same command again: it finishes this step.)\n"; // (Dec 21, 2026) see upload_DMTraits_2Zenodo()
        $this->do_zenodo_stuff($concept);                    // note: exits on a fatal download error
        // (Dec 21, 2026) processed_record_id only if our processed files are the very files of that version (also when this step is finished
        // by a later run, after which the processed files could have been made again)
        $tb = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files"; $name = $this->get_dataset_folder_name($concept, $title);
        $differ = array();
        foreach(self::DM_FILES as $n) { // (Dec 24, 2026) find_data_file(): either name (Taxon.tsv in a folder processed before; taxon.tsv as downloaded now)
            $kind = basename($n, '.tsv');
            if(($m = self::find_data_file("$tb/{$name}_TraitBank/input_files", $kind)) === null) continue;
            $mine = "$tb/{$name}_TraitBank/input_files/$m";
            $got = self::find_data_file("$tb/$name/input_files", $kind);
            if($got === null || md5_file("$tb/$name/input_files/$got") !== md5_file($mine)) $differ[] = $n;
        }
        if($differ) {
            echo "WARNING: our processed files in [{$name}_TraitBank/input_files/] are not the files of record $record_id: [" . implode('], [', $differ) . "]. "
               . "[$concept.processed_record_id] not changed: run the dataset's Jenkins job, which processes record $record_id.\n" . $this->zenodo_record_links($record_id, $concept);
            return array('published' => true, 'record_id' => $record_id, 'processed_differ' => $differ);
        }
        file_put_contents("$tb/$concept.processed_record_id", $record_id);
        // (Dec 21, 2026) the run ends with clickable links to the new version (zenodo_record_links())
        echo "Our processed files are that version's files. [$concept.processed_record_id] = $record_id. Up to date: the latest version of \"$title\" is ours.\n" . $this->zenodo_record_links($record_id, $concept);
        return array('published' => true, 'record_id' => $record_id);
    }
    private function find_from_dwca_record($title)
    {   /* (Dec 21, 2026) the concept ID of the traitbank community's "TraitBank from DwCA" record titled $title (case ignored), '' if none,
           false if the community's list can't be read. Only published records are listed (a draft isn't). */
        if(!($csv = $this->generate_Zenodo_TraitBank_datasets_inCSV())) return false;
        $fh = fopen($csv, "r");
        $fields = fgetcsv($fh, 0, ',', '"', '');
        $hit = '';
        while(($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $rec = array_combine($fields, array_pad($row, count($fields), ''));
            if(($rec['group'] ?? '') === 'from_dwca' && strcasecmp(trim($rec['title']), trim($title)) === 0) { $hit = (string) $rec['concept_id']; break; }
        }
        fclose($fh);
        return $hit;
    }
    private function say_next_command($concept_id, $folder, $concept_file, $task = 'upload_dwcaTraits_2Zenodo', $key = 'folder')
    {   // (Dec 29, 2026) $task, $key: also step 6.1's ('upload_pre_dwcaTraits_2Zenodo', 'source_file'; $folder is then the file name)
        echo "\nConcept ID $concept_id saved in [$concept_file]. Next time, for a new version:\n"
           . "php process_legacy_dwca.php _ '{\"task\": \"$task\", \"concept_id\": \"$concept_id\", \"$key\": \"$folder\"}'\n";
    }
    private function remove_work_folder($dir)
    {   // (Dec 14, 2026) the .gz files and checksums.sha256 made for an upload; made again on the next run
        if(!is_dir($dir)) return;
        foreach(glob("$dir/*") as $f) @unlink($f);
        @rmdir($dir);
    }
    static function generated_by_eol_line($name)
    {   /* (Dec 16, 2026) the line in each record's description, e.g. for FishBase:
           <p>This dataset is generated by EOL from FishBase. Please don't edit it by hand; report any problems to EOL.</p>
           [source] = the dataset's name without a leading concept ID: 13318109_AmphibiaWeb -> AmphibiaWeb. */
        $source = preg_replace('/^\d+_/', '', trim($name));
        return "<p>This dataset is generated by EOL from " . htmlspecialchars($source) . ". Please don't edit it by hand; report any problems to EOL.</p>";
    }
    static function add_generated_by_eol_line($desc, $name)
    {   /* (Dec 16, 2026) $desc with the generated_by_eol_line(): unchanged if it has the line already; else after the "taxon.tsv and trait.tsv
           converted from the ... DwCA." line, or before "How to open the files", or before the "auto uploaded by" lines, or at the end. */
        $line = self::generated_by_eol_line($name);
        if(strpos($desc, $line) !== false) return $desc;
        if(preg_match('~<p>taxon\.tsv and traits?\.tsv converted from the .*? DwCA\.</p>~i', $desc, $m, PREG_OFFSET_CAPTURE)) $at = $m[0][1] + strlen($m[0][0]); // (Dec 24, 2026) also the old "Taxon.tsv and Traits.tsv ..." 
        elseif(($i = strpos($desc, '<p><strong>How to open the files</strong></p>')) !== false) $at = $i;
        elseif(($i = strpos($desc, '<p>-(auto uploaded by <code>')) !== false) $at = $i;
        else return rtrim($desc) . "\n" . $line;
        return substr($desc, 0, $at) . "\n" . $line . "\n" . ltrim(substr($desc, $at), "\n");
    }
    static function legacy_description_new_names($desc, $file_names)
    {   /* (Dec 24, 2026) a new version's description (copied from the previous version) with the new file names ($file_names: the names on
           Zenodo, e.g. taxon.tsv.gz, trait.tsv.gz, checksums.sha256): the line "Taxon.tsv and Traits.tsv converted from the X DwCA." becomes
           "taxon.tsv and trait.tsv converted from the X DwCA.", and "How to open the files" is made again for these files (zenodo_howto_block()),
           before the "auto uploaded by" lines (or at the end). Unchanged if it already is so. */
        $desc = preg_replace('~<p>Taxon\.tsv and Traits\.tsv( converted from the .*? DwCA\.</p>)~', '<p>taxon.tsv and trait.tsv$1', (string) $desc);
        $desc = rtrim(preg_replace('~\s*<p><strong>How to open the files</strong></p>.*?reported as <code>OK</code>\.</p>~s', '', $desc));
        $howto = self::zenodo_howto_block($file_names);
        if($howto === '') return $desc;
        if(($i = strpos($desc, '<p>-(auto uploaded by')) !== false) return rtrim(substr($desc, 0, $i)) . $howto . "\n" . substr($desc, $i);
        return $desc . $howto;
    }
    static function finish_zenodo_description($desc, $file_names)
    {   /* (Dec 14, 2026) a new record's description, finished: when the files are gzipped (with checksums.sha256), how to open them and what
           checksums.sha256 is for (optional); then the "-(auto uploaded by TraitBank DwCA Maintenance MM-DD-YYYY)-" line at the bottom. */
        $desc .= self::zenodo_howto_block($file_names); // after "About the source DwCA" and our lines, before the "auto uploaded by" line
        return self::add_auto_upload_line($desc, self::ZENODO_TOOL);
    }
    static function zenodo_howto_block($file_names)
    {   /* (Dec 21, 2026, from finish_zenodo_description()) "How to open the files" and what checksums.sha256 is for, when the files are gzipped
           (checksums.sha256 among $file_names, the names on Zenodo); '' otherwise. Starts with a newline. */
        $howto = '';
        if(in_array('checksums.sha256', $file_names)) {
            $gz = array_values(array_filter($file_names, fn($f) => str_ends_with($f, '.gz')));
            $list = implode(' ', $gz);
            $howto = "\n<p><strong>How to open the files</strong></p>"
                   . "\n<p>" . htmlspecialchars(implode(' and ', $gz)) . " are compressed with gzip. To use them, just decompress them: double-click each file "
                   . "(macOS and most Linux desktops; on Windows use e.g. 7-Zip), or on the command line:<br><code>gunzip " . htmlspecialchars($list) . "</code><br>"
                   . "This gives " . htmlspecialchars(implode(' and ', array_map(fn($f) => substr($f, 0, -3), $gz))) . ", tab-separated text files.</p>"
                   . "\n<p><strong>checksums.sha256 (optional)</strong></p>"
                   . "\n<p>Using this file is optional: most of the time you just decompress the files, as above.</p>"
                   . "\n<p>What it is: a small text file with the SHA-256 checksum (a fingerprint) of each <em>decompressed</em> file. "
                   . "What it does: it lets you confirm that the files you have are complete and exactly the ones published here (e.g. after a broken download).</p>"
                   . "\n<p>How to use it: put checksums.sha256 in the same folder as the decompressed files and run<br><code>sha256sum -c checksums.sha256</code> (Linux), or<br>"
                   . "<code>shasum -a 256 -c checksums.sha256</code> (macOS).<br>Each file should be reported as <code>OK</code>.</p>";
        }
        return $howto;
    }
    private function legacy_zenodo_metadata($name, $opts = array())
    {   /* (Dec 14, 2026) the deposit metadata of a new record for the legacy DwCA [name]. Creators and license come from the source DwCA's own
           Zenodo record ("source_concept_id", or the [name] row of update_resources/connectors/files/legacy_dwca_zenodo.tsv); the file's
           creators ("Last, First; ...") and license (e.g. cc-by-4.0) are used when given. Returns the metadata, or false (says why).
           (Dec 29, 2026) $opts, both optional (without them: step 8's record, as before):
             'pre_file' => e.g. Brazilian_Flora_TraitBank_1_0.tar.gz: step 6.1's record of that transformed DwCA instead (upload_pre_dwcaTraits_2Zenodo()):
                           title "[name] (DwCA for TraitBank)", keyword "DwCA for TraitBank", the eol_for_traitbank community, its own lines
             'made_from_doi' => step 8: the step 6.1 record's concept DOI (pre_dwca_doi()): a second isDerivedFrom and made_from_line().
                                (Dec 29, 2026) With neither "source_concept_id" nor one in the tsv row, the source DwCA is the one the step 6.1
                                record is derived from (pre_record_source_id()), e.g. 13321077: the same record as with "source_concept_id". */
        $pre  = (string) ($opts['pre_file'] ?? '');
        $made = (string) ($opts['made_from_doi'] ?? '');
        $row = array();
        $settings = dirname(__FILE__) . "/../../update_resources/connectors/files/legacy_dwca_zenodo.tsv"; // in git, like SOURCE_CITATIONS_FILE
        if(is_file($settings)) {
            $lines = file($settings, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $head = explode("\t", (string) array_shift($lines));
            foreach($lines as $line) { $r = array_combine($head, array_pad(explode("\t", $line), count($head), '')); if(trim($r['name']) === $name) { $row = array_map('trim', $r); break; } }
        }
        $source = trim((string) @$this->param['source_concept_id']) ?: (string) @$row['source_concept_id'];
        if($source === '' && $made !== '' && ($source = $this->pre_record_source_id($made)) === false) return false; // (Dec 29, 2026) step 8
        $src = false;
        if($source !== '') {
            if(!($src = $this->zenodo_record_metadata($source))) { echo "\nERROR: Cannot read the source record [$source] on Zenodo.\n"; return false; }
            echo "Source DwCA on Zenodo: \"{$src['title']}\" (concept ID $source, " . ($src['conceptdoi'] ?: $src['doi']) . ")\n";
        }
        $creators = array();
        $contributors = $src ? $src['contributors'] : array(); // with their affiliations and ORCIDs
        if(trim((string) @$row['creators']) !== '') foreach(explode(';', $row['creators']) as $c) { if(trim($c) !== '') $creators[] = array('name' => trim($c)); }
        elseif($src) $creators = $src['creators'];
        $license = trim((string) @$row['license']) ?: ($src ? $src['license'] : '');
        if(!$creators || $license === '') {
            echo "\nERROR: No " . (!$creators ? "creators" : "license") . " for [$name]. Give \"source_concept_id\" (the source DwCA's Zenodo record), or add a row for [$name] to [$settings]: name, source_concept_id, creators, license"
               . ($pre === '' && $made === '' ? "; or publish step 6.1 first and save its concept ID (step 8 then takes the source DwCA from that record)" : '') . ".\n";
            return false;
        }
        // (Dec 14, 2026) order: "About the source DwCA" (the source record's own description) first, then our lines, then (finish_zenodo_description())
        // how to open the files and the "auto uploaded by" line. The source's "auto uploaded by" lines are left out (they are about the source's uploads).
        $desc = '';
        $src_desc = $src ? trim(preg_replace('~\s*<p>-\(auto uploaded by <code>.*?</code> [\d-]+\)-</p>~', '', $src['description'])) : '';
        if($src_desc !== '') $desc .= "<p><strong>About the source DwCA:</strong></p>\n" . $src_desc . "\n<p>" . str_repeat("\u{2014}", 40) . "</p>\n"; // a line between the source's text and ours (Zenodo removes <hr>)
        if($pre !== '') // (Dec 29, 2026) step 6.1: what the file is, and how to open it
            $desc .= "<p>" . htmlspecialchars("$pre: the $name DwCA transformed by EOL for TraitBank. The TraitBank input files (taxon.tsv, trait.tsv) are made from it.") . "</p>"
                   . "\n<p>To open it, double-click it, or on the command line:<br><code>tar -xzf " . htmlspecialchars($pre) . "</code><br>"
                   . "It is a Darwin Core Archive (DwCA): tab-separated text files, described by its meta.xml.</p>";
        else $desc .= "<p>taxon.tsv and trait.tsv converted from the " . htmlspecialchars($name) . " DwCA.</p>";
        $desc .= "\n" . self::generated_by_eol_line($name); // (Dec 16, 2026)
        $doi = $src ? ($src['conceptdoi'] ?: $src['doi']) : '';
        if($doi !== '') $desc .= "\n<p>Source DwCA: <a href=\"https://doi.org/$doi\">https://doi.org/$doi</a></p>";
        if($made !== '') $desc .= "\n" . self::made_from_line($made); // (Dec 29, 2026) step 8: the step 6.1 record it was converted from
        $metadata = array('upload_type' => 'dataset', 'title' => ($pre !== '' ? "$name (" . self::PRE_ZENODO_KEYWORD . ")" : "$name (TraitBank from DwCA)"), 'description' => $desc, // + how to use the files and the "auto uploaded by" line: see finish_zenodo_description()
                          'creators' => $creators, 'keywords' => array($pre !== '' ? self::PRE_ZENODO_KEYWORD : self::ZENODO_KEYWORD), 'license' => $license, 'access_right' => 'open',
                          'communities' => array(array('identifier' => ($pre !== '' ? self::PRE_ZENODO_COMMUNITY : self::ZENODO_COMMUNITY))));
        if($contributors) $metadata['contributors'] = $contributors;
        if($doi !== '') $metadata['related_identifiers'] = array(self::is_derived_from($doi));
        if($made !== '') $metadata['related_identifiers'][] = self::is_derived_from($made);
        return $metadata;
    }
    function download_file_from_zenodo()
    {   // e.g. concept_id 13318109 (AmphibiaWeb): Zenodo's latest version -> Legacy_DwCA_files/13318109_AmphibiaWeb_Amph_text_w_trai_base_on_Pens_Anno/input_files/Archive.zip
        // Downloads only if Zenodo's latest version differs from ours (Legacy_DwCA_files/[concept_id].record_id). Not extracted.
        // Optional "redownload_zip_file_YN": 1 -> asks Zenodo for its latest version now (not from the 1-day cache).
        $concept_id = trim((string) @$this->param['concept_id']);
        if(!preg_match('/^\d+$/', $concept_id)) exit("\nERROR: Missing or invalid \"concept_id\", e.g. \"concept_id\": \"13318109\".\n");

        // Step 1: get latest Zenodo record info using the concept ID
        if(!($arr = $this->get_zenodo_info_using_conceptID($concept_id))) exit("\nERROR: Cannot get Zenodo info for concept ID [$concept_id].\n");
        echo "\nZenodo: [{$arr['title']}] concept ID $concept_id, latest record {$arr['id']}" . ($arr['version'] ? ", version {$arr['version']}" : '') . "\n";
        // folder name: [concept_id]_[supplied_name] e.g. "supplied_name": "AmphibiaWeb" -> 13318109_AmphibiaWeb
        // without supplied_name: [concept_id]_[abbreviated title] e.g. 13318109_AmphibiaWeb_Amph_text_w_trai_base_on_Pens_Anno
        $supplied_name = trim((string) @$this->param['supplied_name']);
        if($supplied_name !== '') {
            if(!preg_match('/^[A-Za-z0-9_-]+$/', $supplied_name)) exit("\nERROR: \"supplied_name\" [$supplied_name] may only have letters, digits, _ and -, e.g. \"supplied_name\": \"AmphibiaWeb\".\n");
            $folder_name = $concept_id . "_" . $supplied_name;
        }
        else $folder_name = $this->get_dataset_folder_name($concept_id, $arr['title']);

        // Step 2, 1st option: the latest version's zip archive -> Legacy_DwCA_files/[concept_id].zip (not extracted)
        if($arr['archive_url'] && ($zip_file = $this->download_zenodo_zip_file($arr['archive_url'], $concept_id))) {
            $paths = array($zip_file);
        }
        // Step 2, 2nd option: no archive_url (e.g. AmphibiaWeb), download the record's files individually
        //         -> Legacy_DwCA_files/[concept_id]_[abbreviated title]/input_files/
        elseif($arr['files']) {
            echo "No usable Zenodo archive URL, will download the files individually.\n";
            if(!($input_dir = $this->download_zenodo_files_individually($arr, $concept_id, $folder_name))) exit("\nERROR: Cannot download Zenodo files individually.\n");
            $paths = array();
            foreach($arr['files'] as $f) $paths[] = $input_dir . basename($f['key']);
        }
        else exit("\nERROR: Zenodo record has no archive URL and no files.\n");

        echo "\nLocal file(s):\n";
        foreach($paths as $path) echo " - $path (" . (is_file($path) ? number_format(filesize($path)) . " bytes" : "missing") . ")\n";

        // Step 3 (optional "file_type", e.g. ".tar.gz"): the final version -> CONTENT_RESOURCE_LOCAL_PATH/[concept_id]_[supplied_name][file_type]
        // e.g. 13318109_AmphibiaWeb.tar.gz. Converted if Zenodo's file is another type (e.g. .zip), else copied as is.
        if(isset($this->param['file_type'])) {
            $file_type = strtolower(trim((string) $this->param['file_type']));
            $final = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/" . $folder_name . $file_type;
            if(!($source = self::pick_archive_file($paths))) exit("\nERROR: Cannot tell which downloaded file to save as [$file_type].\n");
            if(!self::save_final_version($source, $final, $file_type, dirname($source, 2) . "/temp_convert/")) exit("\nERROR: Cannot save final version [$final].\n");
            $paths['final'] = $final;
        }
        return $paths;
    }
    /*================================================================= convert_dwca_to_new_input_files =================================================================*/
    // taxon.tsv: these columns first, in this order (when present), then every other taxon column in file order
    const TAXON_COLUMNS = array('taxonID', 'canonicalName', 'scientificName', 'parentNameUsageID', 'taxonKey', 'taxonMap', 'taxonRank', 'kingdom', 'phylum',
                                'class', 'order', 'family', 'superfamily', 'genus', 'higherClassification', 'taxonRemarks', 'source');
    const MOF_NOT_CARRIED = array('occurrenceID', 'measurementOfTaxon', 'parentMeasurementID'); // MoF columns not written to trait.tsv
    const TRAITS_FIRST    = array('measurementID', 'taxonID', 'scientificName', 'taxonKey');      // trait.tsv: first columns
    const TRAITS_LAST     = array('source', 'referenceID');                                       // trait.tsv: last columns, as in the Zenodo TraitBank datasets
    // (Dec 5, 2026) association rows (association.tab -> trait.tsv, specs A-E in ~/Desktop/standup/Dec3_associations_in_Traits_plan.md): the target taxon,
    // right after measurementType. All 3 must be filled, or the row isn't written (it goes to [name]_TraitBank/debug/[name]_convert_associations_not_written_[date].tsv).
    const TARGET_COLUMNS  = array('targetTaxonID', 'targetScientificName', 'targetTaxonKey');
    const ASSOC_NOT_CARRIED = array('associationID', 'occurrenceID', 'associationType', 'targetOccurrenceID'); // become measurementID, taxonID, measurementType, the target columns
    // (Nov 27, 2026) contributors are Sources (Data Managers' plan): a contributor ID that is a real, unique person ID (FullReferenceSearchAPI::is_person_id():
    // an ORCID, a FishBase collaborator page or a WoRMS person page) goes into referenceID, and into source.tsv with the person's name as
    // its citation (Nov 28, 2026: the master sources.tsv is not changed here, only compared). Any other contributor ID is left out (not carried forward), e.g. a made-up EOL URI or a hash. There is no contributor column any more.
    const MADE_UP_EOL_URI = '~^https?://(?:www\.)?eol\.org/schema/terms/~i'; // e.g. http://eol.org/schema/terms/Amphibiaweb_Zheng_Oong
    const HASH_ID         = '~^[0-9a-f]{32}(?:_[A-Za-z0-9_]+)?$~i';           // e.g. 2db8f17d140d381babcb4976cb0a2e8e or ..._21_ENV (md5)
    // (Dec 31, 2026) "ancestry_in_hC": 1: the columns step 7 leaves out of taxon.tsv (the ancestry is in higherClassification; Katja, ContentImport #54, Dec 30, 2026)
    const ANCESTRY_IN_HC_COLUMNS_OUT = array('parentNameUsageID', 'kingdom', 'phylum', 'class', 'order', 'family', 'genus');
    function convert_dwca_to_new_input_files()
    {   // e.g. concept_id 13318109, supplied_name AmphibiaWeb -- or the same as "source": "13318109_AmphibiaWeb_TB_1_0.tar.gz":
        //   CONTENT_RESOURCE_LOCAL_PATH/13318109_AmphibiaWeb_TB_1_0.tar.gz -> TB_files_from_DwCA/13318109_AmphibiaWeb_TraitBank/input_files/taxon.tsv and trait.tsv
        // (Nov 28, 2026) "source" alone is enough: any legacy DwCA in CONTENT_RESOURCE_LOCAL_PATH, e.g. "FishBase_TraitBank_1_0.tar.gz"
        //   -> TB_files_from_DwCA/FishBase_TraitBank/. concept_id and supplied_name are only used to name the input, the output folder and the report.
        // (Dec 30, 2026) taxon.tsv keeps only the taxa the traits need (the Data Managers, ContentImport #54, Dec 29): see conv_keep_trait_taxa().
        //   "keep_all_taxa": 1 keeps every taxon of the DwCA, as before (for a dataset the Data Managers want whole).
        // (Dec 31, 2026) "ancestry_in_hC": 1 (Brazilian Flora, WoRMS): the ancestry is in higherClassification only (Katja, ContentImport #54, Dec 30, 2026):
        //   no ancestor rows, and no parentNameUsageID or kingdom ... genus columns. Their step 1 is task gen_hC_using_pID_and_ancestry (dwca_utility.php).
        $both_ways = "Give either \"source\" (the DwCA's file name), e.g. \"source\": \"FishBase_TraitBank_1_0.tar.gz\", or \"concept_id\" + \"supplied_name\", e.g. \"concept_id\": \"13318109\", \"supplied_name\": \"AmphibiaWeb\" (for 13318109_AmphibiaWeb_TB_1_0.tar.gz).";
        $concept_id    = trim((string) @$this->param['concept_id']);
        $supplied_name = trim((string) @$this->param['supplied_name']);
        $source        = trim((string) @$this->param['source']);
        if($source !== '') { // the input file's name in CONTENT_RESOURCE_LOCAL_PATH, e.g. 13318109_AmphibiaWeb_TB_1_0.tar.gz or FishBase_TraitBank_1_0.tar.gz
            if(strpos($source, '/') !== false || strpos($source, '\\') !== false) exit("\nERROR: \"source\" [$source] must be a file name only (no folder): the file in CONTENT_RESOURCE_LOCAL_PATH, e.g. \"source\": \"13318109_AmphibiaWeb_TB_1_0.tar.gz\".\n");
            // (Nov 28, 2026) any [name].tar.gz; the name for the output folder and the report is the file name without .tar.gz and without
            // a trailing _TB_1_0 or _TraitBank_1_0: 13318109_AmphibiaWeb_TB_1_0.tar.gz -> 13318109_AmphibiaWeb; FishBase_TraitBank_1_0.tar.gz -> FishBase
            if(($name = self::legacy_dwca_base_name($source)) === null) exit("\nERROR: Invalid \"source\" [$source]: it must be a .tar.gz file whose name has only letters, digits, _ and -, e.g. \"source\": \"FishBase_TraitBank_1_0.tar.gz\" or \"13318109_AmphibiaWeb_TB_1_0.tar.gz\".\n"); // (Dec 29, 2026) the rule shared with step 6.1
            $dwca_file = $source;
            if($concept_id !== '' || $supplied_name !== '') { // also given: must name the same file
                $other = $concept_id . "_" . $supplied_name;
                if($other . "_TB_1_0.tar.gz" !== $source) exit("\nERROR: \"source\" [$source] and \"concept_id\" + \"supplied_name\" [{$other}_TB_1_0.tar.gz] name different files. Give only one of them.\n");
            }
        }
        else {
            if($concept_id === '' && $supplied_name === '') exit("\nERROR: No input given. $both_ways\n");
            if(!preg_match('/^\d+$/', $concept_id)) exit("\nERROR: Missing or invalid \"concept_id\" [$concept_id]. $both_ways\n");
            if(!preg_match('/^[A-Za-z0-9_-]+$/', $supplied_name)) exit("\nERROR: Missing or invalid \"supplied_name\" [$supplied_name]: letters, digits, _ and - only. $both_ways\n");
            $name = $concept_id . "_" . $supplied_name;
            $dwca_file = $name . "_TB_1_0.tar.gz";
        }
        $dwca = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/" . $dwca_file;
        if(!is_file($dwca)) exit("\nERROR: Legacy DwCA not found: [$dwca]\n");
        $out_root = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files_from_DwCA";
        $this->conv_out_dir = "$out_root/{$name}_TraitBank/";
        $this->conv_temp_dir = '';
        $this->conv_debug = array();
        $this->conv_columns = array();
        $this->conv_ref_used = array(); // referenceIDs used in trait.tsv (Nov 29, 2026: not taxon.tsv, which has no referenceID any more)
        $this->conv_src_used = array(); // (Nov 28, 2026) values (whole, and their "|"/";" parts) of the source columns of trait.tsv and taxon.tsv
        $this->conv_trait_taxa = array(); // (Dec 30, 2026) taxonID => '': the taxa trait.tsv uses (taxonID and targetTaxonID)
        $this->conv_summary  = array(); // (Nov 28, 2026) source.tsv rows: identifier => array(type, in the master?) for the summary tables
        $this->conv_mof_src  = array(); // (Dec 1, 2026) the MoF's source values ("|" parts) => '': with a citation, each is a source.tsv row
        // (Dec 1, 2026) the citation for the MoF's source values: this dataset's row ([name]) in the git-tracked SOURCE_CITATIONS_FILE, its date filled in.
        // Not on the command line any more, so it lives in one place only.
        if(array_key_exists('source_citation', $this->param)) exit("\nERROR: \"source_citation\" isn't a parameter any more: it moved to " . self::SOURCE_CITATIONS_FILE . " (row [$name]). Remove it from the command.\n");
        $this->conv_source_citation = self::conv_lookup_source_citation($name);
        // (Dec 15, 2026) AmphibiaWeb only: its taxa's source is https://amphibiaweb.org/species/{taxonID} (AMPHIBIAWEB_SOURCE_URL); '' for every other dataset
        $this->conv_url_pattern = ($name === self::AMPHIBIAWEB_NAME) ? self::AMPHIBIAWEB_SOURCE_URL : '';
        $this->conv_url_map = array();  // the DwCA's furtherInformationURL => the URL from the pattern (for trait.tsv's source)
        $this->conv_url_count = array('taxa' => 0, 'traits' => 0, 'not found' => array());
        // (Dec 18, 2026) TreatmentBank only: referenceID = the article's DOI (or TreatmentB_[md5]), from bibliographicCitation; see TREATMENTBANK_NAME
        $this->conv_tb = ($name === self::TREATMENTBANK_NAME);
        // (Dec 28, 2026) bibliographicCitation left out of trait.tsv: TreatmentBank, and Brazilian Flora when source.tsv cites its sources
        // (its row in SOURCE_CITATIONS_FILE); see BRAZILIAN_FLORA_NAME. Every other dataset keeps it: it's their only citation text.
        $this->conv_no_bibcit = $this->conv_tb || ($name === self::BRAZILIAN_FLORA_NAME && $this->conv_source_citation !== '');
        if($name === self::BRAZILIAN_FLORA_NAME && $this->conv_source_citation === '') echo "\nWARNING: " . self::SOURCE_CITATIONS_FILE . " has no row [$name]: bibliographicCitation is kept in trait.tsv (it would be the traits' only citation).\n";
        $this->conv_tb_refs = array();  // article referenceID => its citation (the first one seen)
        $this->conv_tb_srcs = array();  // Plazi treatment page => "Treatment for [scientificName] extracted from [bibliographicCitation]"
        $this->conv_tb_count = array('DOI:' => 0, 'link' => 0, 'hash' => 0, 'crossref' => 0, 'crossref hash' => 0, 'differ' => 0, 'no citation' => 0); // trait rows
        $this->conv_tb_check = array('DOIs' => 0, 'cut' => 0, 'citations' => 0, 'master' => 0, 'this DOI' => 0, 'own DOI' => 0, 'no DOI' => 0, 'unregistered' => 0, 'not checked' => 0); // conv_tb_check_shared_dois()
        $this->conv_tb_cache = array(); // citation => array(referenceID, how, more than one DOI?): each citation parsed once
        $this->conv_tb_other = array(); // referenceID => array(another citation text => ''): reported
        $this->conv_tb_doi_form = array(); // DOI referenceID in lower case => as first found (one ID per DOI, whatever its case)
        $this->conv_tb_master_cits = array(); // DOI referenceID in lower case => the master's citation (filled by conv_tb_read_master_dois())
        $this->conv_tb_master_dois = $this->conv_tb ? self::conv_tb_read_master_dois() : array();
        $this->conv_contrib = array('kept' => array(), 'excluded' => array(), 'values' => 0); // contributor IDs: kept (id => rows) or excluded (kind => id => rows)
        echo "\nConverting [$dwca]\n      -> [{$this->conv_out_dir}input_files/]\n";

        // read the DwCA
        require_library('connectors/INBioAPI');
        require_library('connectors/GenerateTB_Files_Functions');
        require_library('connectors/FullReferenceSearchAPI'); // is_person_id(): which contributor IDs are kept (Nov 27, 2026)
        $func = new INBioAPI();
        $paths = $func->extract_archive_file($dwca, "meta.xml", array('timeout' => 172800, 'expire_seconds' => 0));
        if(!$paths) exit("\nERROR: Cannot extract [$dwca], or it has no meta.xml.\n");
        $this->conv_temp_dir = $paths['temp_dir'];
        $harvester = new ContentArchiveReader(NULL, $paths['archive_path']);
        $tables = $harvester->tables; // keys are lower-case rowTypes
        $taxon_meta = @$tables['http://rs.tdwg.org/dwc/terms/taxon'][0];
        $mof_meta   = @$tables['http://rs.tdwg.org/dwc/terms/measurementorfact'][0];
        $occ_meta   = @$tables['http://rs.tdwg.org/dwc/terms/occurrence'][0];
        $ref_meta   = @$tables['http://eol.org/schema/reference/reference'][0];
        $assoc_meta = @$tables['http://eol.org/schema/association'][0]; // (Dec 5, 2026) association rows -> trait.tsv
        if(!$taxon_meta) self::conv_exit("The DwCA has no taxon table.");
        if(!$mof_meta && !$assoc_meta) self::conv_exit("The DwCA has no MoF (measurement or fact) table and no association table.");
        if(!$occ_meta)   self::conv_exit("The DwCA has no occurrence table: it's needed to link each MoF and association row to its taxon (occurrenceID -> taxonID).");
        $this->conv_out_root = $out_root; $this->conv_name = $name; // (Dec 5, 2026) for the associations-not-written report
        self::conv_input_row_counts($tables);

        // a fresh output folder each run
        if(is_dir($this->conv_out_dir)) self::empty_folder_keep_analyzed($this->conv_out_dir); // (Dec 7, 2026) keeps neo4j_analyzed/ (analyze_MoF's reports)
        if(!mkdir($this->conv_out_dir . "input_files/", 0775, true)) self::conv_exit("Cannot create folder [{$this->conv_out_dir}input_files/].");
        // (Dec 10, 2026) this dataset's reports go in its own debug/ (was the TB_files_from_DwCA/ root), e.g. TB_files_from_DwCA/FishBase_TraitBank/debug/:
        //   [name]_convert_debug_[date].txt, [name]_convert_associations_not_written_[date].tsv, [prefix]_new_to_be_added_to_master_[date].tsv and its .tsv.gz.
        //   Kept from run to run (empty_folder_keep_analyzed() keeps debug/), like TB_files/X_TraitBank/debug/.
        $this->conv_debug_dir = $this->conv_out_dir . "debug";
        if(!is_dir($this->conv_debug_dir)) { @mkdir($this->conv_debug_dir, 0777, true); @chmod($this->conv_debug_dir, 0777); } // writable by both the web and the Jenkins containers
        if(!is_dir($this->conv_debug_dir)) self::conv_exit("Cannot create folder [{$this->conv_debug_dir}].");

        $taxa     = self::conv_write_taxon($taxon_meta, $this->conv_out_dir . "input_files/taxon.tsv");
        $occ      = self::conv_read_occurrences($occ_meta);
        $this->conv_child_columns = array(); $this->conv_child_total = 0;
        $children = $mof_meta ? self::conv_collect_child_metadata($mof_meta) : array();
        if($this->conv_tb && $mof_meta) self::conv_tb_check_shared_dois($mof_meta); // (Dec 18, 2026) TreatmentBank: a DOI with more than one citation text, checked first
        self::conv_write_traits($mof_meta, $this->conv_out_dir . "input_files/trait.tsv", $taxa, $occ, $children, $assoc_meta);
        // (Dec 30, 2026) after trait.tsv (which taxa it uses) and before source.tsv (only the kept taxa's sources count)
        self::conv_keep_trait_taxa($this->conv_out_dir . "input_files/taxon.tsv", $this->conv_trait_taxa, !empty($this->param['keep_all_taxa']), !empty($this->param['ancestry_in_hC']));
        $names =self::conv_contributor_names(@$tables['http://eol.org/schema/agent/agent'][0]); // kept contributor ID => name
        self::conv_write_references($ref_meta, $this->conv_out_dir . "input_files/source.tsv", $names);
        self::conv_compare_contributors_with_master($names, $name);
        // (Dec 19, 2026) the last step, for every legacy DwCA: a column blank in every row is removed from taxon.tsv and trait.tsv
        // (not source.tsv: its 2 columns are the master's, and always filled)
        foreach(array('taxon.tsv', 'trait.tsv') as $f) self::conv_drop_empty_columns($this->conv_out_dir . "input_files/$f", $f);

        recursive_rmdir($this->conv_temp_dir);
        foreach($this->conv_debug as $topic => $arr) { // counts as "name: count" lines in the report
            foreach($arr as $sub => $v) if(is_int($v)) { unset($this->conv_debug[$topic][$sub]); $this->conv_debug[$topic]["$sub: " . number_format($v)] = ''; }
        }
        // (Dec 10, 2026) starting with when this run was (written every run)
        Functions::start_print_debug($this->conv_debug, $name . "_convert", $this->conv_debug_dir, array("Dataset: $name (from $source)", "Output: {$this->conv_out_dir}input_files/"));
        $report = "{$this->conv_debug_dir}/{$name}_convert_debug_" . date('Y-m-d') . ".txt";
        self::conv_sources_summary($report); // (Nov 28, 2026) the 3 tables, on screen and at the end of the report
        // (Dec 1, 2026) Table 1's "new, to be added to master" rows as their own file, next to the report: [concept_id]_new_to_be_added_to_master_[date].tsv,
        // or without "concept_id", the word before the first "_" of "source": FishBase_TraitBank_1_0.tar.gz -> FishBase_new_to_be_added_to_master_[date].tsv
        // (Dec 10, 2026) with the date in its name (was undated, so each run overwrote the last), and a compressed copy of it: [same name].tsv.gz (Dec 14, 2026: .gz, was .zip)
        $prefix = $concept_id !== '' ? $concept_id : strtok($source, '_');
        self::conv_write_new_to_master($this->conv_out_dir . "input_files/source.tsv", "{$this->conv_debug_dir}/{$prefix}_new_to_be_added_to_master_" . date('Y-m-d') . ".tsv", $report);
        echo "\nReport: [$report]\nDone: [{$this->conv_out_dir}input_files/]\n";
        return array('Taxon' => $this->conv_out_dir . "input_files/taxon.tsv", 'Traits' => $this->conv_out_dir . "input_files/trait.tsv",
                     'Sources' => $this->conv_out_dir . "input_files/source.tsv");
    }
    private function conv_input_row_counts($tables)
    {   // rows per file in the legacy DwCA (header and blank lines not counted), and what the conversion does with each file
        $use = array('http://rs.tdwg.org/dwc/terms/taxon'             => 'taxon.tsv',
                     'http://rs.tdwg.org/dwc/terms/measurementorfact' => 'trait.tsv',
                     'http://rs.tdwg.org/dwc/terms/occurrence'        => 'links MoF and association rows to their taxa; extra columns go to trait.tsv',
                     'http://eol.org/schema/association'              => 'trait.tsv (association rows, with targetTaxonID / targetScientificName / targetTaxonKey)',
                     'http://eol.org/schema/reference/reference'      => 'source.tsv (only the references trait.tsv uses)',
                     'http://eol.org/schema/agent/agent'              => 'only the names of contributors kept (term_homepage -> term_name), if the Terms master has none');
        $topic = "Rows in the legacy DwCA (input)";
        echo "\n$topic:\n";
        foreach($tables as $row_type => $metas) {
            foreach($metas as $meta) {
                $n = 0; $i = 0;
                if($f = fopen($meta->file_uri, 'r')) {
                    while(($row = fgets($f)) !== false) {
                        $i++;
                        if($i <= (int) $meta->ignore_header_lines || trim($row) === '') continue;
                        $n++;
                    }
                    fclose($f);
                }
                $extra = '';
                if($row_type == 'http://rs.tdwg.org/dwc/terms/measurementorfact') {
                    $child = 0;
                    foreach(self::conv_table_rows($meta) as list($line, $rec)) if((string) @$rec['parentMeasurementID'] !== '') $child++;
                    $extra = " (" . number_format($n - $child) . " without a parentMeasurementID, " . number_format($child) . " child rows)";
                }
                $l = str_pad(basename($meta->file_uri), 32) . str_pad(number_format($n), 10, ' ', STR_PAD_LEFT) . " rows$extra -- " . (@$use[$row_type] ?: "not used") . " [$row_type]";
                echo " - $l\n";
                $this->conv_debug[$topic][$l] = '';
            }
        }
    }
    private function conv_keep_trait_taxa($file, $used, $keep_all = false, $ancestry_in_hc = false)
    {   /* (Dec 30, 2026) taxon.tsv keeps only the taxa the traits need, as the Data Managers decided for every legacy dataset
           (ContentImport #54, Jen and Katja, Dec 29, 2026):
             1. the taxa trait.tsv uses ($used, taxonID => '': its taxonID and, in association rows, targetTaxonID);
             2. their whole ancestry path (parentNameUsageID, followed to the top) and, for a synonym, its accepted name (acceptedNameUsageID)
                with that name's path;
             3. the synonyms of every kept taxon (rows whose acceptedNameUsageID is a kept taxon), with their parents.
           Every other taxon is left out (e.g. TreatmentBank: 630,705 of its 727,403 taxa had no traits). A taxon file without these 2 link
           columns keeps just the taxa with traits: each row carries its own ancestry (higherClassification, kingdom ... genus).
           A link to a taxonID not in taxon.tsv can't be followed: counted, and each one listed in the report.
           Each kept taxon's source goes to conv_collect_source() (was in conv_write_taxon()), so a left-out taxon's source makes no source.tsv row.
           $keep_all ("keep_all_taxa": 1): every taxon is kept, as before. Two streamed passes; the file is rewritten only if a taxon is left out.
           (Dec 31, 2026) $ancestry_in_hc ("ancestry_in_hC": 1; Katja, ContentImport #54, Dec 30, 2026, for Brazilian Flora and WoRMS: 1a, 2b, 3 no):
           the ancestry is in higherClassification only. Their step 1 (task gen_hC_using_pID_and_ancestry) built it from the parentNameUsageID chain
           and the kingdom ... genus columns, so here:
             - parentNameUsageID isn't followed: kept are 1. the taxa with traits, their accepted names (acceptedNameUsageID, followed up), and
               3. the synonyms of every kept taxon. No ancestor rows;
             - the kept rows (and the header) are written without parentNameUsageID, kingdom, phylum, class, order, family and genus
               (ANCESTRY_IN_HC_COLUMNS_OUT). With $keep_all every row is kept, and these columns are still removed;
             - (Dec 31, 2026) placeholders are removed from higherClassification: any name with "incertae sedis" (and "NA"). Step 1 keeps a
               group's "incertae sedis" (e.g. "Plantae incertae sedis") only so that step 3 can match the taxon: the Ancestry Index uses them;
             - kept taxa with a blank higherClassification are counted (a warning) and listed in the report.
           Returns the number of taxa kept. */
        if(!($fh = fopen($file, 'r'))) self::conv_exit("Cannot read [$file].");
        $ix = array_flip(explode("\t", rtrim((string) fgets($fh), "\r\n")));
        $ti = $ix['taxonID']; $si = $ix['source'] ?? null;
        $pi = $ix['parentNameUsageID'] ?? null; $ai = $ix['acceptedNameUsageID'] ?? null;
        $all = array(); $par = array(); $acc = array(); // pass 1: every taxonID, and its links (blank and self links left out)
        while(($line = fgets($fh)) !== false) {
            $r = explode("\t", rtrim($line, "\r\n"));
            if(count($r) == 1 && $r[0] === '') continue;
            $id = $r[$ti]; $all[$id] = '';
            if($pi !== null && ($to = trim((string) @$r[$pi])) !== '' && $to !== $id) $par[$id] = $to;
            if($ai !== null && ($to = trim((string) @$r[$ai])) !== '' && $to !== $id) $acc[$id] = $to;
        }
        fclose($fh);
        $total = count($all);
        $keep = array(); $dangling = array(); // dangling: the taxonID linked to => a taxonID that links to it
        if($keep_all) $keep = $all;
        else {
            if($ancestry_in_hc) $par = array(); // (Dec 31, 2026) no ancestor rows: the ancestry is in higherClassification
            $close = function($seed) use (&$keep, &$dangling, $all, $par, $acc) { // adds $seed and everything its links lead to (cycles are safe)
                $stack = array();
                foreach($seed as $id => $x) if(isset($all[$id]) && !isset($keep[$id])) { $keep[$id] = ''; $stack[] = $id; }
                while($stack) {
                    $id = array_pop($stack);
                    foreach(array($par[$id] ?? '', $acc[$id] ?? '') as $to) {
                        if($to === '' || isset($keep[$to])) continue;
                        if(!isset($all[$to])) { if(!isset($dangling[$to])) $dangling[$to] = $id; continue; }
                        $keep[$to] = ''; $stack[] = $to;
                    }
                }
            };
            $close($used);                      // 1 and 2
            $n_traits = count(array_intersect_key($used, $all)); $n_path = count($keep);
            $syn = array();
            foreach($acc as $id => $to) if(isset($keep[$to]) && !isset($keep[$id])) $syn[$id] = '';
            $close($syn);                       // 3
        }
        $left_out = $total - count($keep);
        // pass 2: the kept rows, unchanged (with $ancestry_in_hc: without the columns in ANCESTRY_IN_HC_COLUMNS_OUT); their sources collected
        $drop = array(); $hi = $ix['higherClassification'] ?? null; $blank_hc = array();
        $ph_rows = 0; $ph_names = array(); // (Dec 31, 2026) placeholders removed from higherClassification: rows, and name => count
        if($ancestry_in_hc) foreach(self::ANCESTRY_IN_HC_COLUMNS_OUT as $c) if(isset($ix[$c])) $drop[$ix[$c]] = $c;
        $part = "$file.part"; $out = null;
        if(!($in = fopen($file, 'r'))) self::conv_exit("Cannot read [$file].");
        if(($left_out || $drop || $ancestry_in_hc) && !($out = fopen($part, 'w'))) self::conv_exit("Cannot write [$part].");
        $head = fgets($in);
        if($out) fwrite($out, $drop ? implode("\t", array_diff_key(explode("\t", rtrim($head, "\r\n")), $drop)) . "\n" : $head);
        while(($line = fgets($in)) !== false) {
            $r = explode("\t", rtrim($line, "\r\n"));
            if(count($r) == 1 && $r[0] === '') continue;
            if(!isset($keep[$r[$ti]])) continue;
            if($si !== null) self::conv_collect_source((string) @$r[$si]);
            $hc_changed = false;
            if($ancestry_in_hc && $hi !== null && ($h = (string) @$r[$hi]) !== '') {
                $parts = array();
                foreach(explode('|', $h) as $s) {
                    if(preg_match('/incertae\s+sedis/iu', $s) || strtoupper(trim($s)) === 'NA') { @$ph_names[trim($s)]++; $hc_changed = true; } // \s: also a no-break space (WoRMS's "Septemchitonida incertae sedis")
                    else $parts[] = $s;
                }
                if($hc_changed) { $r[$hi] = implode('|', $parts); $ph_rows++; }
            }
            if($ancestry_in_hc && $hi !== null && trim((string) @$r[$hi]) === '') $blank_hc[$r[$ti]] = (string) @$r[$ix['scientificName'] ?? $ti];
            if($out) fwrite($out, ($drop || $hc_changed) ? implode("\t", array_diff_key($r, $drop)) . "\n" : $line);
        }
        fclose($in);
        if($out) {
            fclose($out);
            if(!rename($part, $file)) { @unlink($part); self::conv_exit("Cannot replace [$file] with its copy without the taxa (or columns) left out."); }
        }
        $nf = fn($x) => number_format($x);
        if($keep_all) $msg = "taxon.tsv: kept all " . $nf($total) . " taxa (\"keep_all_taxa\": 1)";
        elseif($ancestry_in_hc) $msg = "taxon.tsv: kept " . $nf(count($keep)) . " of " . $nf($total) . " taxa (ancestry in higherClassification, \"ancestry_in_hC\": 1; Katja, ContentImport #54, Dec 30, 2026): with traits "
                  . $nf($n_traits) . " (association targets included); their accepted names " . $nf($n_path - $n_traits) . "; synonyms of kept taxa " . $nf(count($keep) - $n_path)
                  . "; left out " . $nf($left_out) . " (no ancestor rows)";
        else $msg = "taxon.tsv: kept " . $nf(count($keep)) . " of " . $nf($total) . " taxa (the Data Managers, ContentImport #54, Dec 29, 2026): with traits " . $nf($n_traits)
                  . " (association targets included); their ancestry and accepted names " . $nf($n_path - $n_traits) . "; synonyms of kept taxa (and their parents) "
                  . $nf(count($keep) - $n_path) . "; left out " . $nf($left_out)
                  . ($pi === null && $ai === null ? " (no parentNameUsageID or acceptedNameUsageID: each row carries its own ancestry)" : '');
        echo "\n$msg\n"; $this->conv_debug['Counts'][$msg] = '';
        if($ancestry_in_hc) {
            $l = "taxon.tsv: columns removed (\"ancestry_in_hC\": 1, the ancestry is in higherClassification): " . ($drop ? implode(', ', $drop) : 'none (the file has none of ' . implode(', ', self::ANCESTRY_IN_HC_COLUMNS_OUT) . ')');
            echo "$l\n"; $this->conv_debug['Counts'][$l] = '';
            if($hi !== null) { // (Dec 31, 2026)
                $l = "taxon.tsv higherClassification: placeholders removed (\"incertae sedis\", NA; step 1 keeps e.g. \"Plantae incertae sedis\" only for step 3's Ancestry Index): "
                   . ($ph_rows ? $nf(array_sum($ph_names)) . " names (" . $nf(count($ph_names)) . " distinct) in " . $nf($ph_rows) . " rows" : 'none');
                echo "$l\n"; $this->conv_debug['Counts'][$l] = '';
                arsort($ph_names);
                foreach($ph_names as $s => $n) $this->conv_debug["taxon.tsv higherClassification: placeholders removed (name, rows)"]["$s\t$n"] = '';
            }
            if($hi === null) { $l = "WARNING: taxon.tsv has no higherClassification column, but \"ancestry_in_hC\": 1 was given: the kept taxa have no ancestry."; echo "$l\n"; $this->conv_debug['Counts'][$l] = ''; }
            elseif($blank_hc) {
                $l = "WARNING: kept taxa with a blank higherClassification (e.g. a kingdom, or a taxon placed only in \"Biota incertae sedis\"): " . $nf(count($blank_hc));
                echo "$l\n"; $this->conv_debug['Counts'][$l] = '';
                foreach($blank_hc as $id => $sn) $this->conv_debug["taxon.tsv: kept taxa with a blank higherClassification"]["$id\t$sn"] = '';
            }
        }
        if($dangling) {
            $l = "taxon.tsv: links to taxa not in taxon.tsv (" . ($ancestry_in_hc ? "acceptedNameUsageID" : "parentNameUsageID or acceptedNameUsageID") . "), not followed: " . $nf(count($dangling));
            echo "$l\n"; $this->conv_debug['Counts'][$l] = '';
            foreach($dangling as $to => $from) $this->conv_debug["taxon.tsv: links to taxa not in taxon.tsv, not followed"]["$to (e.g. from taxonID $from)"] = '';
        }
        return count($keep);
    }
    private function conv_drop_empty_columns($file, $label)
    {   /* (Dec 19, 2026) the convert's last step, for every legacy DwCA: a column with no value (blank, or only spaces) in any row is removed
           from $file, e.g. GloBI's trait.tsv: 33 of its 43 columns (institutionCode, sex, lifeStage, locality, ..., measurementValue). Each
           removal is in the convert report ("Columns removed: empty in every row") and on screen. Streamed: one pass finds them (it stops as
           soon as every column has a value), and the file is rewritten only if one is empty. A file with no data row is left as it is.
           Returns the removed column names. */
        if(!($fh = fopen($file, 'r'))) self::conv_exit("Cannot read [$file].");
        $cols = explode("\t", rtrim((string) fgets($fh), "\r\n"));
        $empty = array_flip(array_keys($cols)); $rows = 0;
        while($empty && ($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n"); if($line === '') continue;
            $rows++; // the columns with a value in this row (built-in array functions: GloBI's 6 million rows)
            foreach(array_intersect_key(array_filter(array_map('trim', explode("\t", $line)), 'strlen'), $empty) as $i => $x) unset($empty[$i]);
        }
        fclose($fh);
        if(!$empty || !$rows || count($empty) == count($cols)) { echo "\n$label: no column is empty in every row\n"; return array(); }
        $removed = array_values(array_intersect_key($cols, $empty));
        $keep = array_diff_key($cols, $empty);
        $part = "$file.part"; $n = 0; $pad = array_fill(0, count($cols), ''); // a short row (shouldn't be) still gets every kept column
        if(!($in = fopen($file, 'r')) || !($out = fopen($part, 'w'))) self::conv_exit("Cannot rewrite [$file] without its empty columns.");
        while(($line = fgets($in)) !== false) {
            $line = rtrim($line, "\r\n"); if($line === '') continue;
            fwrite($out, implode("\t", array_intersect_key(explode("\t", $line) + $pad, $keep)) . "\n"); $n++;
        }
        fclose($in); fclose($out);
        if(!rename($part, $file)) { @unlink($part); self::conv_exit("Cannot replace [$file] with its copy without the empty columns."); }
        $msg = "$label: " . count($removed) . " of " . count($cols) . " columns removed, empty in every one of its " . number_format($n - 1) . " rows: " . implode(', ', $removed);
        echo "\n$msg\n";
        $this->conv_debug['Columns removed: empty in every row'][$msg] = '';
        return $removed;
    }
    private function conv_exit($reason)
    {   // stops the conversion: no half-written output is left
        echo "\nERROR: $reason\nWill terminate.\n";
        if($this->conv_temp_dir && is_dir($this->conv_temp_dir)) recursive_rmdir($this->conv_temp_dir);
        if(@$this->conv_out_dir && is_dir($this->conv_out_dir)) { // (Dec 7, 2026) keeps neo4j_analyzed/; the folder goes only if nothing else is left
            self::empty_folder_keep_analyzed($this->conv_out_dir); @rmdir($this->conv_out_dir);
        }
        exit(1);
    }
    private function conv_report_new_columns($file_label, $columns, $known)
    {   // information only: columns not in the 21 Zenodo TraitBank datasets ($GLOBALS['taxon_columns'] / ['trait_columns']) are kept
        $topic = "New columns: not in the 21 Zenodo TraitBank datasets (kept)";
        $new = array_values(array_diff($columns, $known));
        if(!$new) { echo "\n$file_label: no new columns"; $this->conv_debug[$topic]["$file_label: no new columns"] = ''; return; }
        echo "\nNOTE: $file_label has " . number_format(count($new)) . " column(s) not in the 21 Zenodo TraitBank datasets: " . implode(', ', $new) . " (kept)";
        foreach($new as $c) $this->conv_debug[$topic]["$file_label: $c"] = '';
    }
    private function conv_short_name($uri)
    {   // column name from a term URI, e.g. 'http://purl.org/dc/terms/contributor' -> 'contributor' (same rule as Functions::shorten_record())
        return (string) key(Functions::shorten_record(array($uri => '')));
    }
    private function conv_table_columns($meta)
    {   // column position => name, from meta.xml; plus columns in the file's header row beyond those in meta.xml (e.g. sex, lifeStage added by hand)
        if(isset($this->conv_columns[$meta->file_uri])) return $this->conv_columns[$meta->file_uri];
        $names = array();
        foreach($meta->fields as $index => $field) if($field['term']) $names[$index] = self::conv_short_name($field['term']);
        if($meta->ignore_header_lines && ($f = fopen($meta->file_uri, 'r'))) {
            $head = explode("\t", rtrim((string) fgets($f), "\r\n"));
            fclose($f);
            $max = $names ? max(array_keys($names)) : -1;
            foreach($head as $index => $h) {
                $h = trim($h);
                if($index <= $max || $h === '' || in_array($h, $names)) continue;
                $names[$index] = $h;
                $this->conv_debug["Columns read from the file's header row (not in meta.xml)"][basename($meta->file_uri) . ": $h"] = '';
            }
        }
        return $this->conv_columns[$meta->file_uri] = $names;
    }
    private function conv_table_rows($meta)
    {   // yields array(line number, record keyed by column name)
        $names = self::conv_table_columns($meta);
        $i = 0;
        foreach(new FileIterator($meta->file_uri) as $row) {
            $i++;
            if($i <= (int) $meta->ignore_header_lines) continue;
            $row = rtrim((string) $row, "\r\n");
            if(trim($row) === '') continue;
            $tmp = explode("\t", $row);
            $rec = array();
            foreach($names as $index => $col) $rec[$col] = trim((string) @$tmp[$index]);
            yield array($i, $rec);
        }
    }
    private function conv_write_taxon($meta, $file)
    {   // taxon table -> taxon.tsv (EOLid renamed taxonKey). Returns taxonID => array(scientificName, taxonKey)
        $where = "Taxon table [" . basename($meta->file_uri) . "]";
        $cols = array_values(self::conv_table_columns($meta));
        $required = "Required: taxonID, scientificName (never blank), taxonKey (or EOLid) and taxonMap (may be blank).";
        foreach(array('taxonID', 'scientificName', 'taxonMap') as $c) if(!in_array($c, $cols)) self::conv_exit("$where has no [$c] column. $required");
        $has_eolid = in_array('EOLid', $cols);
        if($has_eolid && in_array('taxonKey', $cols)) self::conv_exit("$where has both EOLid and taxonKey columns. EOLid becomes taxonKey, so it must have only one of them.");
        if(!$has_eolid && !in_array('taxonKey', $cols)) self::conv_exit("$where has no [taxonKey] column (nor EOLid, which becomes taxonKey). $required");
        if($has_eolid) $cols[array_search('EOLid', $cols)] = 'taxonKey';
        // taxonRemarks: only real remarks are kept (match_taxa_2DH's notes removed); the column is left out if no real remark is left
        $remarks = array('kept' => 0, 'notes removed' => 0);
        if(in_array('taxonRemarks', $cols)) {
            $any = false;
            foreach(self::conv_table_rows($meta) as list($line, $rec)) if(self::conv_clean_taxon_remarks($rec['taxonRemarks']) !== '') { $any = true; break; }
            if(!$any) {
                $cols = array_values(array_diff($cols, array('taxonRemarks')));
                $l = "taxon.tsv: taxonRemarks left out, it had only match_taxa_2DH's notes (e.g. 'Trait: [ IndexGroup:[...] ... ]', 'No canonical match')";
                echo "\n$l"; $this->conv_debug["Counts"][$l] = '';
            }
        }
        // furtherInformationURL goes into source: appended with "|" if source already has a value; pipe-separated values are unique
        $has_url = in_array('furtherInformationURL', $cols);
        if($has_url) {
            $cols = array_values(array_diff($cols, array('furtherInformationURL')));
            if(!in_array('source', $cols)) $cols[] = 'source';
        }
        $url = array('moved' => 0, 'appended' => 0, 'already there' => 0);
        // (Nov 29, 2026) no referenceID in taxon.tsv: a taxon's references are not Sources (none of the 21 Zenodo TraitBank datasets has one in
        // its taxon file). The column is left out, and its references don't go into source.tsv (only trait.tsv's referenceID does).
        $has_taxon_ref = in_array('referenceID', $cols);
        if($has_taxon_ref) $cols = array_values(array_diff($cols, array('referenceID')));
        $order = array_merge(array_values(array_intersect(self::TAXON_COLUMNS, $cols)), array_values(array_diff($cols, self::TAXON_COLUMNS)));

        $f = Functions::file_open($file, "w");
        fwrite($f, implode("\t", $order) . "\n");
        self::conv_report_new_columns('taxon.tsv', $order, $GLOBALS['taxon_columns']);
        $taxa = array(); $written = 0; $taxon_ref_rows = 0; $taxon_ref_ids = array();
        foreach(self::conv_table_rows($meta) as list($line, $rec)) {
            if($has_eolid) { $rec['taxonKey'] = $rec['EOLid']; unset($rec['EOLid']); }
            if(isset($rec['higherClassification'])) $rec['higherClassification'] = trim($rec['higherClassification'], "| "); // 'Animalia|...|Ranidae|' -> 'Animalia|...|Ranidae'
            if(in_array('taxonRemarks', $order)) {
                $clean = self::conv_clean_taxon_remarks($rec['taxonRemarks']);
                if($clean !== $rec['taxonRemarks']) $remarks['notes removed']++;
                if($clean !== '') $remarks['kept']++;
                $rec['taxonRemarks'] = $clean;
            }
            if($rec['taxonID'] === '')        { fclose($f); self::conv_exit("$where, line " . number_format($line) . ": blank taxonID (scientificName [{$rec['scientificName']}]). $required"); }
            if($rec['scientificName'] === '') { fclose($f); self::conv_exit("$where, line " . number_format($line) . ": blank scientificName (taxonID [{$rec['taxonID']}]). $required"); }
            if(isset($taxa[$rec['taxonID']])) { // keep the first
                $this->conv_debug["Taxon: duplicate taxonID, only its first row written"]["taxonID {$rec['taxonID']}, line " . number_format($line)] = '';
                continue;
            }
            if($this->conv_url_pattern !== '') { // (Dec 15, 2026) the pattern's URL replaces the DwCA's furtherInformationURL
                $u = $has_url ? trim((string) $rec['furtherInformationURL']) : '';
                $new = str_replace('{taxonID}', rawurlencode($rec['taxonID']), $this->conv_url_pattern);
                if($u !== '') $this->conv_url_map[$u] = $new;
                $s = trim((string) @$rec['source']);
                $parts = array();
                foreach(explode('|', $s) as $p) if(($p = trim($p)) !== '' && $p !== $u) $parts[] = $p; // the old URL dropped, other values kept
                $rec['source'] = self::conv_merge_values(implode('|', $parts), array($new));
                unset($rec['furtherInformationURL']);
                $this->conv_url_count['taxa']++;
            }
            elseif($has_url) {
                $u = trim((string) $rec['furtherInformationURL']); $s = trim((string) @$rec['source']);
                if($u !== '') {
                    if(in_array($u, array_map('trim', explode('|', $s)))) $url['already there']++;
                    else { $url['moved']++; if($s !== '') $url['appended']++; }
                }
                $rec['source'] = self::conv_merge_values($s, array($u));
                unset($rec['furtherInformationURL']);
            }
            if($has_taxon_ref && trim((string) $rec['referenceID']) !== '') { // (Nov 29, 2026) left out: counted for the report only
                $taxon_ref_rows++;
                foreach(explode('|', self::conv_reference_ids($rec['referenceID'])) as $id) if($id !== '') $taxon_ref_ids[$id] = '';
            }
            // (Dec 30, 2026) its source is collected (conv_collect_source()) by conv_keep_trait_taxa(), only if the taxon is kept
            $out = array();
            foreach($order as $c) $out[] = @$rec[$c];
            fwrite($f, implode("\t", $out) . "\n");
            $taxa[$rec['taxonID']] = array($rec['scientificName'], $rec['taxonKey']);
            $written++;
        }
        fclose($f);
        echo "\ntaxon.tsv: [" . number_format($written) . "] rows" . ($has_eolid ? ", EOLid renamed taxonKey" : '') . ".\n";
        $this->conv_debug["Counts"]["taxon.tsv rows: " . number_format($written) . ($has_eolid ? " (EOLid renamed taxonKey)" : '')] = '';
        if($has_taxon_ref) {
            $l = "taxon.tsv: referenceID left out (a taxon's references are not Sources): it had " . number_format(count($taxon_ref_ids)) . " distinct reference IDs in " .
                 number_format($taxon_ref_rows) . " rows; they're not in source.tsv unless trait.tsv uses them too";
            echo "$l\n"; $this->conv_debug["Counts"][$l] = '';
        }
        if($this->conv_url_pattern !== '') {
            $l = "taxon.tsv: source set from the pattern [{$this->conv_url_pattern}] in " . number_format($this->conv_url_count['taxa']) .
                 " rows; the DwCA's furtherInformationURL not used";
            echo "$l\n"; $this->conv_debug["Counts"][$l] = '';
        }
        elseif($has_url) {
            $l = "taxon.tsv: furtherInformationURL put in source in " . number_format($url['moved']) . " rows (appended with \"|\" to an existing source in " .
                 number_format($url['appended']) . "; already in source, not repeated, in " . number_format($url['already there']) . ")";
            echo "$l\n"; $this->conv_debug["Counts"][$l] = '';
        }
        if(in_array('taxonRemarks', $order)) {
            $l = "taxon.tsv taxonRemarks: real remarks kept in " . number_format($remarks['kept']) . " rows; match_taxa_2DH's notes removed in " . number_format($remarks['notes removed']) . " rows";
            echo "$l\n"; $this->conv_debug["Counts"][$l] = '';
        }
        return $taxa;
    }
    private function conv_clean_taxon_remarks($str)
    {   // taxonRemarks without the notes match_taxa_2DH.php writes while matching names to EOL IDs (DwCA_MatchTaxa2DH.php), e.g.
        // 'Trait: [ IndexGroup:[Tetrapoda] - IndexHC:[...] ]', 'No canonical match'. Notes are joined to other remarks with ' || '.
        $notes = array('Cannot be matched at all', 'No canonical match', 'No higherClassification', 'With higherClassification but cannot be mapped to any index group.');
        $keep = array();
        foreach(explode(' || ', (string) $str) as $part) {
            $part = trim(str_replace('-no rank-', '', $part));
            $part = trim(preg_replace('/\s*=>\s*conflict IndexGroup mapping \[[^\]]*\]/', '', $part));
            if($part === '' || in_array($part, $notes) || preg_match('/^Trait: \[ IndexGroup:/', $part)) continue;
            $keep[] = $part;
        }
        return implode(' || ', $keep);
    }
    private function conv_read_occurrences($meta)
    {   // occurrenceID => taxonID. (Dec 5, 2026) a plain string, to fit GloBI's 13 million occurrences in memory; any other non-blank
        // column (e.g. sex, lifeStage) goes to $this->conv_occ_meta[occurrenceID] = array(column => value), only for the rows that have one
        $where = "Occurrence table [" . basename($meta->file_uri) . "]";
        $cols = array_values(self::conv_table_columns($meta));
        foreach(array('occurrenceID', 'taxonID') as $c) if(!in_array($c, $cols)) self::conv_exit("$where has no [$c] column.");
        $extra = array_values(array_diff($cols, array('occurrenceID', 'taxonID')));
        $occ = array(); $n = 0; $this->conv_occ_meta = array();
        foreach(self::conv_table_rows($meta) as list($line, $rec)) {
            $n++;
            $m = array();
            foreach($extra as $c) if($rec[$c] !== '') $m[$c] = $rec[$c];
            $occ[$rec['occurrenceID']] = $rec['taxonID'];
            if($m) $this->conv_occ_meta[$rec['occurrenceID']] = $m;
        }
        $this->conv_occ_columns = $extra;
        $msg = "Occurrence rows: " . number_format($n) . "; " . ($extra ? "columns added to trait.tsv: " . implode(", ", $extra) : "only occurrenceID and taxonID, used only to link MoF rows to their taxa");
        echo "\n$msg\n";
        $this->conv_debug["Counts"][$msg] = '';
        return $occ;
    }
    private function conv_collect_child_metadata($meta)
    {   // MoF pass 1: child rows (with a parentMeasurementID) -> top-level measurementID => array(column => values)
        $where = "MoF table [" . basename($meta->file_uri) . "]";
        $cols = array_values(self::conv_table_columns($meta));
        foreach(array('measurementID', 'occurrenceID', 'measurementType', 'measurementValue') as $c) if(!in_array($c, $cols)) self::conv_exit("$where has no [$c] column.");
        $excluded = array_flip((array) @$GLOBALS['excluded_metadata_as_columns']);
        $parent_of = array(); $child_vals = array();
        $this->conv_child_columns = array(); // first-seen order
        foreach(self::conv_table_rows($meta) as list($line, $rec)) {
            $pID = (string) @$rec['parentMeasurementID'];
            if($pID === '') continue;
            $parent_of[$rec['measurementID']] = $pID;
            $col = self::conv_short_name($rec['measurementType']);
            if(isset($excluded[$col]) || isset($excluded[$rec['measurementType']])) { @$this->conv_debug["Child rows not made into columns (excluded_metadata_as_columns)"][$col]++; continue; }
            if($rec['measurementValue'] === '' || $col === '') { @$this->conv_debug["Child rows left out: blank measurementType or measurementValue"]["$where"]++; continue; }
            if(in_array($col, array_merge(self::TRAITS_FIRST, self::MOF_NOT_CARRIED))) { @$this->conv_debug["Child rows left out: their column name is reserved"][$col]++; continue; }
            $child_vals[$rec['measurementID']] = array($col, $rec['measurementValue']);
            $this->conv_child_columns[$col] = '';
        }
        $this->conv_child_columns = array_keys($this->conv_child_columns);
        $children = array();
        foreach($child_vals as $mID => $cv) {
            // the top-level ancestor: a grandchild's values go to the trait at the top of its chain
            $top = $mID; $seen = array();
            while(isset($parent_of[$top]) && !isset($seen[$top])) { $seen[$top] = ''; $top = $parent_of[$top]; }
            if(isset($parent_of[$top])) { $this->conv_debug["Child rows left out: parentMeasurementID loop"][$mID] = ''; continue; }
            $children[$top][$cv[0]][] = $cv[1];
        }
        $this->conv_child_total = count($parent_of);
        return $children;
    }
    private function conv_merge_values($existing, $vals)
    {   // "a|b" + array(b, c) -> "a|b|c": pipe-separated, unique, no blanks
        $all = $existing === '' ? array() : explode('|', $existing);
        $all = array_filter(array_map('trim', array_merge($all, $vals)), fn($v) => $v !== '');
        return implode('|', array_values(array_unique($all)));
    }
    private function conv_collect_source($value)
    {   // (Nov 28, 2026) a source value, whole and its "|"/";" parts: those that are reference identifiers are written to source.tsv
        $value = trim($value);
        if($value === '') return;
        $this->conv_src_used[$value] = '';
        foreach(preg_split('/[;|]/', $value) as $part) if(($part = trim($part)) !== '') $this->conv_src_used[$part] = '';
    }
    private function conv_reference_ids($str)
    {   // "a;b" -> "a|b". Every ";" is a separator except the one in old-style (SICI) DOIs, which end in "CO;2" or "co;2-3",
        // e.g. https://doi.org/10.1890/0012-9615(2001)071[0401:RAROAL]2.0.CO;2 -- protected first, restored after the split.
        $str = preg_replace('/(co);(\d(?:-[0-9a-z])?)(?=\s*(?:;|\||$))/i', "$1\x01$2", $str);
        $parts = preg_split('/[;|]/', $str);
        return self::conv_merge_values('', str_replace("\x01", ';', $parts));
    }
    private function conv_write_traits($meta, $file, $taxa, $occ, $children, $assoc_meta = null)
    {   // MoF pass 2: every row without a parentMeasurementID -> a trait.tsv row.
        // (Dec 5, 2026) then every association.tab row -> a trait.tsv row with the target taxon (TARGET_COLUMNS); $meta (MoF) may be null, e.g. GloBI
        $mof_cols = $meta ? array_values(array_diff(self::conv_table_columns($meta), self::MOF_NOT_CARRIED)) : array();
        $assoc_cols = $assoc_meta ? array_values(array_diff(self::conv_table_columns($assoc_meta), self::ASSOC_NOT_CARRIED)) : array();
        $meta_cols = array_values(array_diff(array_merge($this->conv_child_columns, $this->conv_occ_columns), $mof_cols, self::TRAITS_FIRST, self::MOF_NOT_CARRIED));
        $all = array_values(array_unique(array_merge($mof_cols, $meta_cols, $assoc_cols)));
        if($assoc_meta) foreach(array('measurementType', 'measurementValue') as $c) if(!in_array($c, $all)) $all[] = $c; // an association table alone (GloBI)
        $has_contributor = in_array('contributor', $all); // (Nov 27, 2026) no contributor column: kept IDs go to referenceID (see MADE_UP_EOL_URI)
        $all = array_values(array_diff($all, array('contributor')));
        if($has_contributor && !in_array('referenceID', $all)) $all[] = 'referenceID';
        if($this->conv_tb && !in_array('referenceID', $all)) $all[] = 'referenceID'; // (Dec 18, 2026) TreatmentBank: the article
        // (Dec 18, 2026) TreatmentBank: not written; still read for referenceID and source.tsv. (Dec 28, 2026) Brazilian Flora too: see BRAZILIAN_FLORA_NAME
        $bibcit_left_out = $this->conv_no_bibcit && in_array('bibliographicCitation', $all);
        if($this->conv_no_bibcit) $all = array_values(array_diff($all, array('bibliographicCitation')));
        $middle = array_values(array_diff($all, self::TRAITS_FIRST, self::TRAITS_LAST, self::TARGET_COLUMNS));
        if($assoc_meta) { // the target columns right after measurementType
            $pos = array_search('measurementType', $middle);
            array_splice($middle, $pos === false ? 0 : $pos + 1, 0, self::TARGET_COLUMNS);
        }
        $head = array_merge(self::TRAITS_FIRST, $middle, array_values(array_intersect(self::TRAITS_LAST, $all)));
        $this->conv_has_contributor = $has_contributor; $this->conv_ref_changed = 0;

        $f = Functions::file_open($file, "w");
        fwrite($f, implode("\t", $head) . "\n");
        self::conv_report_new_columns('trait.tsv', $head, $GLOBALS['trait_columns']);
        $written = 0; $context = 0; $used = array(); $taxa_with_traits = array();
        $skip = array('no occurrence' => 0, 'no taxon' => 0);
        foreach($meta ? self::conv_table_rows($meta) : array() as list($line, $rec)) {
            if((string) @$rec['parentMeasurementID'] !== '') continue; // child rows are columns of their parent
            $mID = $rec['measurementID'];
            $oID = $rec['occurrenceID'];
            if(!isset($occ[$oID])) {
                $skip['no occurrence']++;
                $this->conv_debug["Traits left out: occurrenceID not in the occurrence table"][$oID] = '';
                continue;
            }
            $taxonID = $occ[$oID];
            if(!($t = @$taxa[$taxonID])) {
                $skip['no taxon']++;
                $this->conv_debug["Traits left out: the occurrence's taxonID not in the taxon table"][$taxonID] = '';
                continue;
            }
            if(strtolower((string) @$rec['measurementOfTaxon']) != 'true') $context++;
            $rec['taxonID'] = $taxonID; $rec['scientificName'] = $t[0]; $rec['taxonKey'] = $t[1];
            foreach(@$children[$mID] ?: array() as $col => $vals) $rec[$col] = self::conv_merge_values((string) @$rec[$col], $vals);
            foreach(@$this->conv_occ_meta[$oID] ?: array() as $col => $val) if(in_array($col, $head)) $rec[$col] = self::conv_merge_values((string) @$rec[$col], array($val));
            self::conv_finish_row($f, $rec, $head);
            $used[$mID] = '';
            $taxa_with_traits[$taxonID] = '';
            $written++;
        }
        $assoc = $assoc_meta ? self::conv_write_association_rows($f, $assoc_meta, $taxa, $occ, $head, $taxa_with_traits) : null;
        $this->conv_trait_taxa = $taxa_with_traits + ($assoc ? $assoc['targets'] : array()); // (Dec 30, 2026) every taxon trait.tsv uses: for conv_keep_trait_taxa()
        if(!$assoc_meta) @unlink(self::conv_assoc_not_written_file()); // a same-day rerun: no stale report
        if(!$assoc_meta) Functions::prepend_report_header(self::conv_assoc_not_written_file(), array(), self::ASSOC_NOT_WRITTEN_COLUMNS); // (Dec 14, 2026) nothing to report: no file, older ones deleted
        fclose($f);

        // child rows whose top-level parent wasn't written
        foreach($children as $top => $cols) {
            if(isset($used[$top])) continue;
            foreach($cols as $col => $vals) @$this->conv_debug["Child rows left out: their parent trait isn't in trait.tsv"]["$col (parent $top)"] += count($vals);
        }
        $merged = array();
        foreach($children as $top => $cols) if(isset($used[$top])) foreach($cols as $col => $vals) @$merged[$col] += count($vals);

        $lines = array("trait.tsv rows: " . number_format($written + ($assoc ? $assoc['written'] : 0)) . " (MoF rows without a parentMeasurementID: " . number_format($written)
                           . "; association rows: " . number_format($assoc ? $assoc['written'] : 0) . ")",
                       "Taxa with traits: " . number_format(count($taxa_with_traits)) . " (of " . number_format(count($taxa)) . " in taxon.tsv; association rows count their source taxon)",
                       "Child MoF rows: " . number_format($this->conv_child_total) . ($merged ? "; added to their parent trait as columns: " . implode(", ", array_map(fn($c, $n) => "$c " . number_format($n), array_keys($merged), $merged)) : ''),
                       "Context rows (no parentMeasurementID, measurementOfTaxon not true), written as trait rows: " . number_format($context),
                       "Traits left out: occurrenceID not in the occurrence table: " . number_format($skip['no occurrence']) . "; taxonID not in the taxon table: " . number_format($skip['no taxon']),
                       "referenceID: ';' changed to '|' in " . number_format($this->conv_ref_changed) . " rows",
                       "trait.tsv columns: " . implode(", ", $head));
        if($bibcit_left_out && !$this->conv_tb) $lines[] = "bibliographicCitation: left out of trait.tsv (Dec 28, 2026); source.tsv cites each trait's source instead, with row [{$this->conv_name}] of " . self::SOURCE_CITATIONS_FILE;
        if($assoc) {
            $lines[] = "Association rows (association.tab): read " . number_format($assoc['read']) . ", written " . number_format($assoc['written']) . ", not written " . number_format($assoc['not written'])
                     . ($assoc['not written'] ? " (every one with its reason: " . basename($assoc['file']) . ")" : '');
            foreach($assoc['reasons'] as $why => $n) $lines[] = "  Association rows not written: $why: " . number_format($n);
            if($assoc['target taxa']) $lines[] = "Target taxa of the association rows: " . number_format($assoc['target taxa']) . " distinct, each a row in taxon.tsv";
        }
        if($this->conv_url_pattern !== '') { // (Dec 15, 2026)
            $nf = $this->conv_url_count['not found'];
            $lines[] = "trait.tsv: source URLs replaced by the pattern [{$this->conv_url_pattern}] in " . number_format($this->conv_url_count['traits']) .
                       " rows; source URLs not from taxon.tsv (kept as they are): " . number_format(count($nf));
            foreach($nf as $u => $n) $this->conv_debug["trait.tsv: source URL not from taxon.tsv, kept as it is (not replaced by the pattern)"]["$u  (rows: $n)"] = '';
        }
        if($this->conv_tb) { // (Dec 18, 2026)
            $c = $this->conv_tb_count; $nf = fn($x) => number_format($x);
            $dois = count(array_filter(array_keys($this->conv_tb_refs), fn($id) => strpos($id, 'TreatmentB_') !== 0));
            $lines[] = "TreatmentBank referenceID, from bibliographicCitation: the DOI after 'DOI:' " . $nf($c['DOI:']) . " rows; a DOI from a link " . $nf($c['link'])
                     . " rows; no DOI, TreatmentB_[md5] " . $nf($c['hash']) . " rows; the citation's DOI is another article's: its own DOI (CrossRef/DataCite) " . $nf($c['crossref'])
                     . " rows, none found, TreatmentB_[md5] " . $nf($c['crossref hash']) . " rows; no bibliographicCitation, no referenceID " . $nf($c['no citation']) . " rows"
                     . "; more than one DOI in the citation " . $nf($c['differ']) . " rows";
            $lines[] = "TreatmentBank articles: " . $nf(count($this->conv_tb_refs)) . " (DOIs " . $nf($dois) . ", TreatmentB_ " . $nf(count($this->conv_tb_refs) - $dois)
                     . "); DOIs still with more than one citation text after the check (the first kept): " . $nf(count($this->conv_tb_other)) . "; Plazi treatment pages: " . $nf(count($this->conv_tb_srcs));
            $k = $this->conv_tb_check;
            $lines[] = "TreatmentBank: DOIs found with more than one citation text: " . $nf($k['DOIs']) . ", old-style DOIs cut short: " . $nf($k['cut']) . ", DOIs the master sources.tsv has with another citation text: " . $nf($k['master'])
                     . " (" . $nf($k['citations']) . " citations), checked with CrossRef/DataCite: this DOI's article " . $nf($k['this DOI']) . "; another article, with its own DOI " . $nf($k['own DOI'])
                     . "; another article, no DOI of its own found (TreatmentB_) " . $nf($k['no DOI']) . "; neither CrossRef nor DataCite has the DOI, kept (the master has it) " . $nf($k['unregistered']) . "; not checked (re-run) " . $nf($k['not checked']);
            foreach($this->conv_tb_other as $id => $others) $this->conv_debug["TreatmentBank: the same article ID with more than one citation text (source.tsv keeps the first)"]["$id -- kept: [{$this->conv_tb_refs[$id]}] also: [" . implode('] [', array_keys($others)) . "]"] = '';
        }
        foreach($lines as $l) { echo "\n$l"; $this->conv_debug["Counts"][$l] = ''; }
        if($has_contributor) self::conv_report_contributors();
        echo "\n";
    }
    private function conv_finish_row($f, $rec, $head)
    {   // (Dec 5, 2026, from conv_write_traits) the last steps of a trait.tsv row, MoF or association: referenceIDs, sources, contributors; then written
        if($this->conv_tb) self::conv_tb_finish_row($rec); // (Dec 18, 2026) TreatmentBank: referenceID from bibliographicCitation
        if(isset($rec['referenceID']) && $rec['referenceID'] !== '') {
            $new = self::conv_reference_ids($rec['referenceID']);
            if($new !== $rec['referenceID']) { $this->conv_ref_changed++; $rec['referenceID'] = $new; }
            foreach(explode('|', $rec['referenceID']) as $id) if($id !== '') $this->conv_ref_used[$id] = '';
        }
        if($this->conv_url_pattern !== '' && (string) @$rec['source'] !== '') { // (Dec 15, 2026) a taxon's old URL becomes the pattern's URL
            $parts = array(); $hit = false;
            foreach(explode('|', $rec['source']) as $p) {
                $p = trim($p); if($p === '') continue;
                if(isset($this->conv_url_map[$p])) { $p = $this->conv_url_map[$p]; $hit = true; }
                elseif(preg_match('/^https?:\/\//i', $p) && !in_array($p, $this->conv_url_map)) $this->conv_url_count['not found'][$p] = ($this->conv_url_count['not found'][$p] ?? 0) + 1;
                $parts[] = $p;
            }
            $rec['source'] = implode('|', array_values(array_unique($parts)));
            if($hit) $this->conv_url_count['traits']++;
        }
        self::conv_collect_source((string) @$rec['source']); // (Nov 28, 2026) a source that is a reference identifier goes into source.tsv
        foreach(explode('|', (string) @$rec['source']) as $s) if(($s = trim($s)) !== '') $this->conv_mof_src[$s] = ''; // (Dec 1, 2026) "|" only: a ";" may be part of a URL
        if($this->conv_has_contributor && (string) @$rec['contributor'] !== '') { // after the referenceIDs: a contributor ID kept is added to them
            $kept = self::conv_sort_contributors($rec['contributor']);
            if($kept) $rec['referenceID'] = self::conv_merge_values((string) @$rec['referenceID'], $kept);
        }
        $out = array();
        foreach($head as $c) $out[] = (string) @$rec[$c];
        fwrite($f, implode("\t", $out) . "\n");
    }
    private function conv_write_association_rows($f, $meta, $taxa, $occ, $head, &$taxa_with_traits)
    {   // (Dec 5, 2026) association.tab -> trait.tsv rows (specs A-E, ~/Desktop/standup/Dec3_associations_in_Traits_plan.md):
        //   measurementID = associationID; measurementType = associationType; taxonID, scientificName, taxonKey = the source taxon;
        //   targetTaxonID, targetScientificName, targetTaxonKey = the target taxon (targetOccurrenceID -> occurrence -> taxon); measurementValue blank.
        // A row whose source or target can't give all 3 is not written: it goes to [name]_TraitBank/debug/[name]_convert_associations_not_written_[date].tsv, with its reason.
        $where = "Association table [" . basename($meta->file_uri) . "]";
        $cols = array_values(self::conv_table_columns($meta));
        foreach(array('associationID', 'occurrenceID', 'associationType', 'targetOccurrenceID') as $c) if(!in_array($c, $cols)) self::conv_exit("$where has no [$c] column.");
        $ret = array('read' => 0, 'written' => 0, 'not written' => 0, 'reasons' => array(), 'target taxa' => 0,
                     'file' => self::conv_assoc_not_written_file());
        if(is_file($ret['file'])) unlink($ret['file']); // a fresh report each run (only written if a row is left out)
        $report = null; $targets = array();
        foreach(self::conv_table_rows($meta) as list($line, $rec)) {
            $ret['read']++;
            $why = array();
            $s = self::conv_association_taxon($rec['occurrenceID'], $occ, $taxa, 'source', $why);
            $t = self::conv_association_taxon($rec['targetOccurrenceID'], $occ, $taxa, 'target', $why);
            if($why) {
                $why = implode('; ', $why);
                $ret['not written']++; @$ret['reasons'][$why]++;
                if(!$report) {
                    $report = Functions::file_open($ret['file'], "w");
                    fwrite($report, implode("\t", self::ASSOC_NOT_WRITTEN_COLUMNS) . "\n");
                }
                $clean = fn($x) => str_replace(array("\t", "\r", "\n"), ' ', (string) $x);
                fwrite($report, implode("\t", array_map($clean, array($rec['associationID'], $rec['occurrenceID'], $rec['targetOccurrenceID'], $rec['associationType'], $why))) . "\n");
                continue;
            }
            $row = $rec;
            foreach(self::ASSOC_NOT_CARRIED as $c) unset($row[$c]);
            $row['measurementID'] = $rec['associationID'];
            $row['measurementType'] = $rec['associationType'];
            $row['measurementValue'] = '';
            list($row['taxonID'], $row['scientificName'], $row['taxonKey']) = $s;
            list($row['targetTaxonID'], $row['targetScientificName'], $row['targetTaxonKey']) = $t;
            // the source occurrence's own columns (e.g. WoRMS lifeStage), as for a MoF row; the target's details are on its own taxon.tsv row (spec C)
            foreach(@$this->conv_occ_meta[$rec['occurrenceID']] ?: array() as $col => $val) if(in_array($col, $head)) $row[$col] = self::conv_merge_values((string) @$row[$col], array($val));
            self::conv_finish_row($f, $row, $head);
            $taxa_with_traits[$s[0]] = ''; $targets[$t[0]] = '';
            $ret['written']++;
        }
        if($report) fclose($report);
        // (Dec 14, 2026) none left out: no file, and the older ones are deleted (Functions::prepend_report_header()). (Dec 21, 2026) a plain table,
        // no "# Run:" lines (they broke the table): the counts are in the convert's debug report ("Association rows (association.tab): read ...")
        Functions::prepend_report_header($ret['file'], array(), self::ASSOC_NOT_WRITTEN_COLUMNS);
        arsort($ret['reasons']);
        $ret['target taxa'] = count($targets);
        $ret['targets'] = $targets; // (Dec 30, 2026) taxonID => '': conv_keep_trait_taxa() keeps them in taxon.tsv
        return $ret;
    }
    private function conv_assoc_not_written_file()
    {   // (Dec 10, 2026) this run's report of the associations not written to trait.tsv
        return "{$this->conv_debug_dir}/{$this->conv_name}_convert_associations_not_written_" . date('Y-m-d') . ".tsv"; // (Dec 10, 2026) in debug/
    }
    private function conv_association_taxon($oID, $occ, $taxa, $role, &$why)
    {   // (Dec 5, 2026) an association's source or target: occurrenceID -> array(taxonID, scientificName, taxonKey); adds a reason to $why if it can't
        if($oID === '' || !isset($occ[$oID]))  { $why[] = "$role occurrence not in the occurrence table"; return null; }
        $taxonID = $occ[$oID];
        if($taxonID === '')                     { $why[] = "$role occurrence has no taxonID"; return null; }
        if(!($t = @$taxa[$taxonID]))           { $why[] = "$role taxonID not in the taxon table"; return null; }
        if(trim((string) $t[0]) === '')         { $why[] = "$role taxon has no scientificName"; return null; }
        if(trim((string) $t[1]) === '')         { $why[] = "$role taxon has no taxonKey (EOLid)"; return null; }
        return array($taxonID, $t[0], $t[1]);
    }
    private function conv_sort_contributors($value)
    {   // (Nov 27, 2026) one row's contributor value ("id1|id2", or ";"): returns the IDs kept (real person IDs); the others are counted as left out
        $kept = array();
        foreach(preg_split('/[;|]/', (string) $value) as $id) {
            $id = trim($id);
            if($id === '') continue;
            $this->conv_contrib['values']++;
            if(FullReferenceSearchAPI::is_person_id($id) !== '') { $kept[] = $id; @$this->conv_contrib['kept'][$id]++; continue; }
            if(preg_match(self::MADE_UP_EOL_URI, $id)) $kind = 'a made-up EOL URI';
            elseif(preg_match(self::HASH_ID, $id))     $kind = 'a hash';
            else                                        $kind = 'not an ORCID, FishBase collaborator page or WoRMS person page';
            @$this->conv_contrib['excluded'][$kind][$id]++;
        }
        return $kept;
    }
    private function conv_report_contributors()
    {   // counts of the contributor IDs kept (moved to referenceID) and left out, with examples
        $c = $this->conv_contrib; $topic = "Contributors (no contributor column any more; Data Managers' plan, Nov 27, 2026)";
        $n_out = array_sum(array_map('count', $c['excluded']));
        $lines = array("Contributor values read: " . number_format($c['values']) . " (the MoF's contributor column and its child rows of type contributor)",
                       "Kept, moved to referenceID (an ORCID, a FishBase collaborator page or a WoRMS person page): " . number_format(count($c['kept'])) . " distinct IDs, "
                           . number_format(array_sum($c['kept'])) . " values",
                       "Left out, not carried forward: " . number_format($n_out) . " distinct IDs, " . number_format(array_sum(array_map('array_sum', $c['excluded']))) . " values");
        foreach($c['excluded'] as $kind => $ids) {
            $ex = array_slice(array_keys($ids), 0, 3);
            $lines[] = "  left out, $kind: " . number_format(count($ids)) . " distinct IDs, e.g. " . implode(", ", $ex);
        }
        foreach($lines as $l) { echo "\n$l"; $this->conv_debug[$topic][$l] = ''; }
        foreach($c['excluded'] as $kind => $ids) foreach($ids as $id => $n) $this->conv_debug["Contributors left out: $kind"]["$id ($n values)"] = '';
    }
    private function conv_contributor_names($agent_meta)
    {   // (Nov 27, 2026) the name of each contributor ID kept: from the Terms master (terms.tsv: uri -> name), else the DwCA's agent table
        // (term_homepage -> term_name). Returns array(id => name); an ID with no name isn't in it.
        $want = $this->conv_contrib['kept'];
        if(!$want) return array();
        $names = array();
        if($terms = $this->get_generic_file_path(22776577, 'terms')) { // 22776577 = Terms
            $h = fopen($terms, 'r');
            $head = array_map('trim', explode("\t", rtrim((string) fgets($h), "\r\n")));
            $c_uri = array_search('uri', $head); $c_name = array_search('name', $head);
            if($c_uri !== false && $c_name !== false) {
                while(($line = fgets($h)) !== false) {
                    $f = explode("\t", rtrim($line, "\r\n"));
                    $uri = trim((string) @$f[$c_uri]); $nm = trim((string) @$f[$c_name]);
                    if($uri !== '' && $nm !== '' && isset($want[$uri]) && !isset($names[$uri])) $names[$uri] = $nm;
                }
            }
            fclose($h);
            echo "\nContributor names from the Terms master [" . basename($terms) . "]: " . number_format(count($names)) . " of " . number_format(count($want));
        }
        else echo "\nWARNING: the Terms master (terms.tsv) wasn't found: contributor names come only from the DwCA's agent table, if it has one.";
        if($agent_meta && count($names) < count($want)) {
            $cols = array_values(self::conv_table_columns($agent_meta)); $from_agent = 0;
            if(in_array('term_homepage', $cols) && in_array('term_name', $cols)) {
                foreach(self::conv_table_rows($agent_meta) as list($line, $rec)) {
                    $id = $rec['term_homepage']; $nm = trim(preg_replace('/\s+/', ' ', $rec['term_name']));
                    if($id !== '' && $nm !== '' && isset($want[$id]) && !isset($names[$id])) { $names[$id] = $nm; $from_agent++; }
                }
            }
            echo "\nContributor names from the DwCA's agent table: " . number_format($from_agent);
        }
        return $names;
    }
    private function conv_compare_contributors_with_master($names, $name)
    {   // (Nov 27, 2026) the kept contributors with a name are written to source.tsv (identifier = their ID, citation = their name).
        // (Nov 28, 2026) the master sources.tsv is NOT changed here any more: it is only compared (read-only), and the report says which
        // contributors are new to it. They are added to the master later, like any other new source (e.g. References Maintenance's "Citations to add").
        // A kept ID with no name stays in referenceID only; References Maintenance's unmappable list will list it.
        $topic = "Contributors vs the master sources.tsv (master not changed)";
        if(!$this->conv_contrib['kept']) return;
        $no_name = array_diff_key($this->conv_contrib['kept'], $names);
        // (Dec 2, 2026) each one is also printed: in trait.tsv's referenceID, but no source.tsv row says who it is
        if($no_name) {
            echo "\nContributor IDs not found in the agent table (nor the Terms list), so not in source.tsv (still in trait.tsv referenceID): " . number_format(count($no_name));
            foreach($no_name as $id => $vals) echo "\n  $id (" . number_format($vals) . " values)";
        }
        foreach($no_name as $id => $vals) $this->conv_debug["Contributor IDs not found in the agent table (nor the Terms list): not in source.tsv; still in trait.tsv referenceID"]["$id (" . number_format($vals) . " values)"] = '';
        $master = array(); // identifier => citation, only for our contributors
        $shared_file = @glob(rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/22776838_*/input_files/sources.tsv")[0];
        if($shared_file && ($h = fopen($shared_file, 'r'))) {
            while(($row = fgets($h)) !== false) {
                $tmp = explode("\t", rtrim($row, "\r\n"));
                $id = trim((string) @$tmp[0]);
                if(isset($names[$id]) && !isset($master[$id])) $master[$id] = trim(preg_replace('/\s+/', ' ', (string) @$tmp[1]));
            }
            fclose($h);
        }
        $new = array_diff_key($names, $master);
        $differs = array_filter($master, fn($cit, $id) => $cit !== $names[$id], ARRAY_FILTER_USE_BOTH);
        $lines = array("Contributors in source.tsv (with a name): " . number_format(count($names)),
                       $shared_file ? "Already in the master sources.tsv: " . number_format(count($master)) . " (with a different citation: " . number_format(count($differs)) . "); new to the master: " . number_format(count($new)) . " (not added: the master is not changed by this task)"
                                    : "The master sources.tsv (TB_files/22776838_*/input_files/) not found: not compared",
                       "Not found in the agent table (nor the Terms list), so not in source.tsv (still in referenceID; References Maintenance will list it as unmappable): " . number_format(count($no_name)));
        foreach($lines as $l) { echo "\n$l"; $this->conv_debug[$topic][$l] = ''; }
        foreach($new as $id => $cit) $this->conv_debug["Contributors new to the master sources.tsv (in source.tsv; not added to the master)"]["$id\t$cit"] = '';
        foreach($differs as $id => $cit) $this->conv_debug["Contributors already in the master with a different citation"]["$id -- master: [$cit] ours: [{$names[$id]}]"] = '';
        echo "\n";
    }
    private function conv_sources_summary($report_file)
    {   // (Nov 28, 2026) 3 tables about source.tsv, printed and appended to the report (the report printer sorts lines, so they're written here):
        //   1. source.tsv rows by type (source, referenceID, contributor): already in the master / new, to be added to the master / total
        //   2. the new referenceID rows: with a DOI as identifier / without / total
        //   3. the contributor IDs: kept (a person ID: ORCID, FishBase or WoRMS person page) / discarded: a made-up EOL URI or a hash / discarded: other / total
        //      (Dec 31, 2026) relabeled: Jen (ContentImport #39) asked whether the made-up ones are discarded too; both 'discarded' columns are.
        $m = !empty($this->conv_master_found); $n = fn($x) => number_format($x);
        $t1 = array(); foreach(array('source', 'referenceID', 'contributor') as $k) $t1[$k] = array('in' => 0, 'new' => 0);
        $doi = 0; $no_doi = 0;
        foreach($this->conv_summary as $id => list($type, $in)) {
            $t1[$type][($m && $in) ? 'in' : 'new']++;
            if($type == 'referenceID' && !($m && $in)) { if(preg_match('~^https?://(?:dx\.)?doi\.org/~i', $id)) $doi++; else $no_doi++; }
        }
        $valid = count((array) @$this->conv_contrib['kept']);
        $ex = (array) @$this->conv_contrib['excluded'];
        $madeup = count((array) @$ex['a made-up EOL URI']) + count((array) @$ex['a hash']);
        $other  = count((array) @$ex['not an ORCID, FishBase collaborator page or WoRMS person page']);
        $with_name = $t1['contributor']['in'] + $t1['contributor']['new'];
        $row = fn($cells, $w) => implode('  ', array_map(fn($c, $i) => $i == 0 ? str_pad($c, $w[$i]) : str_pad($c, $w[$i], ' ', STR_PAD_LEFT), $cells, array_keys($cells)));
        $out = array();
        $total = 0; foreach($t1 as $v) $total += $v['in'] + $v['new'];
        $w = array(14, 18, 30, 10);
        $out[] = "Table 1. source.tsv: " . $n($total) . " rows" . ($m ? '' : " (the master sources.tsv was not found: all counted as new)");
        $out[] = $row(array('type', 'already in master', 'new, to be added to master', 'total'), $w);
        foreach($t1 as $k => $v) $out[] = $row(array("/$k", $m ? $n($v['in']) : 'n/a', $n($v['new']), $n($v['in'] + $v['new'])), $w);
        $out[] = $row(array('total', $m ? $n(array_sum(array_column($t1, 'in'))) : 'n/a', $n(array_sum(array_column($t1, 'new'))), $n($total)), $w);
        $out[] = "";
        $w = array(14, 12, 14, 10);
        $out[] = "Table 2. New, to be added to the master: " . $n($doi + $no_doi) . " referenceID rows";
        $out[] = $row(array('', 'with DOI', 'without DOI', 'total'), $w);
        $out[] = $row(array('/referenceID', $n($doi), $n($no_doi), $n($doi + $no_doi)), $w);
        $out[] = "";
        $w = array(18, 36, 18, 10);
        $out[] = "Table 3. Contributors: " . $n($valid + $madeup + $other) . " distinct IDs";
        $out[] = $row(array('kept: person ID', 'discarded: made-up EOL URI or hash', 'discarded: other', 'total'), $w);
        $out[] = $row(array($n($valid), $n($madeup), $n($other), $n($valid + $madeup + $other)), $w);
        $out[] = "(person ID = an ORCID, a FishBase collaborator page or a WoRMS person page: " . $n($with_name) . " with a name, added to source.tsv; "
               . $n($valid - $with_name) . " not found in the agent table (nor the Terms list), so not in source.tsv. "
               . "Discarded IDs are in neither trait.tsv nor source.tsv.)"; // (Dec 2, 2026) clearer; those IDs are listed above and in the report
        echo "\n\nsource.tsv summary\n" . implode("\n", $out) . "\n";
        if($report_file && ($h = @fopen($report_file, 'a'))) {
            fwrite($h, "=============================================================[" . date('Y-m-d') . "]\nsource.tsv summary\n" . implode("\n", $out) . "\n");
            fclose($h);
        }
    }
    private function conv_write_references($meta, $file, $names = array())
    {   // reference table -> source.tsv (identifier, citation, as the master TB_files/22776838_Sources/input_files/sources.tsv):
        // only the references trait.tsv uses, in the order of the reference table; compared with the master sources.tsv.
        // (Nov 27, 2026) then the contributors kept, with their name as citation ($names: id => name). Was References.tsv (identifier, full_reference).
        $topic = "source.tsv";
        $f = Functions::file_open($file, "w");
        fwrite($f, "identifier\tcitation\n");
        $written = array(); $blank = 0;
        if($meta) {
            $cols = array_values(self::conv_table_columns($meta));
            foreach(array('identifier', 'full_reference') as $c) if(!in_array($c, $cols)) { fclose($f); self::conv_exit("Reference table [" . basename($meta->file_uri) . "] has no [$c] column."); }
            foreach(self::conv_table_rows($meta) as list($line, $rec)) {
                $id = $rec['identifier'];
                if((!isset($this->conv_ref_used[$id]) && !isset($this->conv_src_used[$id])) || isset($written[$id])) continue; // not used as referenceID (trait.tsv) or source, or a duplicate identifier (first kept)
                $full = trim(preg_replace('/\s+/', ' ', $rec['full_reference'])); // no tabs or line breaks inside a field
                if($full === '') { $blank++; $this->conv_debug["source.tsv: blank citation (written anyway)"][$id] = ''; }
                fwrite($f, "$id\t$full\n");
                $written[$id] = $full;
            }
        }
        if($this->conv_tb) { // (Dec 18, 2026) TreatmentBank: the Plazi pages, then the articles (see TREATMENTBANK_NAME)
            foreach(array($this->conv_tb_srcs, $this->conv_tb_refs) as $rows) foreach($rows as $id => $cit) {
                if(isset($written[$id])) continue;
                fwrite($f, "$id\t$cit\n"); $written[$id] = $cit;
            }
        }
        $people = 0;
        foreach(array_keys($written) as $id) $this->conv_summary[$id] = array(isset($this->conv_ref_used[$id]) ? 'referenceID' : 'source', false); // (Nov 28, 2026)
        // (Dec 1, 2026) the MoF's source values, with the dataset's citation (SOURCE_CITATIONS_FILE): once each; one that is already a reference keeps its
        // reference citation, and one that is a kept contributor keeps its name
        $src_rows = 0; $src_as_ref = 0;
        foreach(array_keys($this->conv_mof_src) as $id) {
            if(isset($written[$id])) { $src_as_ref++; continue; }
            if($this->conv_source_citation === '' || isset($names[$id])) continue;
            fwrite($f, "$id\t{$this->conv_source_citation}\n"); $src_rows++; $this->conv_summary[$id] = array('source', false);
        }
        foreach($names as $id => $nm) { if(isset($written[$id])) continue; fwrite($f, "$id\t$nm\n"); $people++; $this->conv_summary[$id] = array('contributor', false); } // contributors kept (Nov 27, 2026)
        fclose($f);
        if($this->conv_tb) $src_lines = array("TreatmentBank source.tsv rows: Plazi treatment pages (/source), cited \"Treatment for [scientificName] extracted from [bibliographicCitation]\": " . number_format(count($this->conv_tb_srcs))
                                            . "; articles (/referenceID), cited [bibliographicCitation]: " . number_format(count($this->conv_tb_refs))); // (Dec 18, 2026)
        else {
            $src_lines = array("MoF source values: " . number_format(count($this->conv_mof_src)) . " distinct; already a reference (its citation kept): " . number_format($src_as_ref)
                             . "; in source.tsv with the supplied citation: " . number_format($src_rows));
            if($this->conv_source_citation !== '') $src_lines[] = "Citation used for them (" . self::SOURCE_CITATIONS_FILE . ", row [{$this->conv_name}]): " . $this->conv_source_citation;
            elseif(count($this->conv_mof_src) > $src_as_ref) $src_lines[] = "The other " . number_format(count($this->conv_mof_src) - $src_as_ref) . " are not in source.tsv: " . self::SOURCE_CITATIONS_FILE . " has no row [{$this->conv_name}] (add one, with the dataset's citation, to add them)";
        }
        foreach($src_lines as $l) { echo "\n$l"; $this->conv_debug["Counts"][$l] = ''; }
        $missing = array_diff_key($this->conv_ref_used, $written);
        foreach(array_keys($missing) as $id) $this->conv_debug["source.tsv: referenceID used in trait.tsv but not in the reference table"][$id] = '';

        // compared with the master sources (TB_files/22776838_Sources/input_files/sources.tsv)
        $shared_file = @glob(rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/22776838_*/input_files/sources.tsv")[0];
        $this->conv_master_found = (bool) $shared_file;
        $in_shared = 0; $differs = 0; $in_master = array(); // (Nov 28, 2026) identifier => '' for the references already in the master
        if($shared_file && ($h = fopen($shared_file, 'r'))) {
            while(($row = fgets($h)) !== false) {
                $tmp = explode("\t", rtrim($row, "\r\n"));
                $id = trim((string) @$tmp[0]);
                if(isset($this->conv_summary[$id])) $this->conv_summary[$id][1] = true; // (Nov 28, 2026) for the summary tables (references and contributors)
                if(!isset($written[$id]) || isset($in_master[$id])) continue;
                $in_shared++; $in_master[$id] = '';
                $theirs = trim(preg_replace('/\s+/', ' ', (string) @$tmp[1]));
                if($theirs !== $written[$id]) { $differs++; $this->conv_debug["source.tsv: already in the master sources.tsv, with a different citation"]["$id -- ours: [{$written[$id]}] shared: [$theirs]"] = ''; }
            }
            fclose($h);
        }
        $lines = array($this->conv_tb ? "source.tsv rows: " . number_format(count($written) + $src_rows + $people) . ": Plazi treatment pages " . number_format(count($this->conv_tb_srcs)) // (Dec 18, 2026) TreatmentBank
                                      . "; articles " . number_format(count($this->conv_tb_refs)) . "; contributors kept, with their name: " . number_format($people)
                                    : "source.tsv rows: " . number_format(count($written) + $src_rows + $people) . ": MoF source values with the supplied citation " . number_format($src_rows) . "; references " . number_format(count($written)) . " (of " . number_format(count($this->conv_ref_used)) . " distinct referenceIDs in trait.tsv from the reference table); not in the reference table: " . number_format(count($missing)) . "; blank citation: " . number_format($blank)
                           . "; contributors kept, with their name: " . number_format($people),
                       $shared_file ? "References already in the master sources.tsv: " . number_format($in_shared) . " (same citation: " . number_format($in_shared - $differs) . ", different: " . number_format($differs) . "); new: " . number_format(count($written) - $in_shared)
                                    : "The master sources.tsv (TB_files/22776838_*/input_files/) not found: not compared");
        foreach($lines as $l) { echo "\n$l"; $this->conv_debug["Counts"][$l] = ''; }
        echo "\n";
        if(!$meta && $this->conv_ref_used && !$this->conv_tb) echo "\nWARNING: the DwCA has no reference table: source.tsv has no references.\n"; // (Dec 18, 2026) not TreatmentBank: its references come from bibliographicCitation
    }
    private function conv_write_new_to_master($sources_file, $out_file, $report_file)
    {   // (Dec 1, 2026) the source.tsv rows not in the master sources.tsv (the same test as Table 1's "new, to be added to master"), in source.tsv's
        // order, as identifier + citation (ready for References Maintenance's "Citations to add").
        // (Dec 14, 2026) written only when a row is new (reports only when something is found): with none, no file or .gz, and this report's
        // older dated files (.tsv, .tsv.gz, and the .tsv.zip of earlier runs) are deleted, so an old list isn't taken for the current one.
        // No "# Run:" header lines (it is used as-is): its name has the date. Also compressed, to $out_file.gz (gzip -n -9), e.g. to send it
        // (Dec 14, 2026: .gz, as our other files; it was a .zip from Dec 10).
        $in = Functions::file_open($sources_file, "r");
        $out = Functions::file_open($out_file, "w");
        fwrite($out, "identifier\tcitation\n");
        $n = 0; $first = true;
        while(($line = fgets($in)) !== false) {
            if($first) { $first = false; continue; } // header
            $id = (string) explode("\t", rtrim($line, "\r\n"))[0];
            if($id === '' || !isset($this->conv_summary[$id]) || $this->conv_summary[$id][1]) continue; // in the master
            fwrite($out, rtrim($line, "\r\n") . "\n"); $n++;
        }
        fclose($in); fclose($out);
        if($n == 0) {
            $removed = Functions::remove_dated_reports($out_file); // the .tsv just written (header only) + older dated .tsv
            $zip_re = '/^' . preg_quote(preg_replace('/\d{4}-\d\d-\d\d\.tsv$/', '', basename($out_file)), '/') . '\d{4}-\d\d-\d\d\.tsv\.(gz|zip)$/';
            foreach(scandir(dirname($out_file)) as $f) if(preg_match($zip_re, $f) && @unlink(dirname($out_file) . "/$f")) $removed++;
            $removed--; // not counting today's header-only .tsv
            $l = "New, to be added to the master: 0 rows (no file written" . ($removed > 0 ? "; older reports removed: $removed" : '') . ")"
               . (empty($this->conv_master_found) ? " (the master sources.tsv was not found)" : '');
            echo "\n$l\n";
            if($report_file && ($h = @fopen($report_file, 'a'))) { fwrite($h, "\n$l\n"); fclose($h); }
            return;
        }
        // the .gz (Dec 14, 2026; was .zip): streamed, no name or time stamp in it (gzip -n), like the files we upload to Zenodo
        $rc = 1; $o = array();
        exec("gzip -n -9 -c " . escapeshellarg($out_file) . " > " . escapeshellarg("$out_file.gz"), $o, $rc);
        $gzipped = ($rc == 0 && is_file("$out_file.gz") && filesize("$out_file.gz") > 0);
        if(!$gzipped) { @unlink("$out_file.gz"); echo "\nWARNING: cannot gzip [$out_file]; the .tsv is fine.\n"; }
        $l = "New, to be added to the master: " . number_format($n) . " rows -> [$out_file]" . ($gzipped ? " (gzipped: [" . basename($out_file) . ".gz])" : '') . (empty($this->conv_master_found) ? " (the master sources.tsv was not found: all rows counted as new)" : '');
        echo "\n$l\n";
        if($report_file && ($h = @fopen($report_file, 'a'))) { fwrite($h, "\n$l\n"); fclose($h); }
    }
    /* (Dec 15, 2026) AmphibiaWeb only, no other dataset: each taxon's source in taxon.tsv is https://amphibiaweb.org/species/{taxonID}
       (e.g. https://amphibiaweb.org/species/1822), not the DwCA's long furtherInformationURL (e.g. http://amphibiaweb.org/cgi/amphib_query?
       where-genus=Vitreorana&where-species=parvula&account=amphibiaweb). trait.tsv's source values that are a taxon's furtherInformationURL get
       that taxon's new URL, and so do source.tsv and new_to_be_added_to_master. */
    const AMPHIBIAWEB_NAME       = '13318109_AmphibiaWeb'; // the convert's [name] (output folder 13318109_AmphibiaWeb_TraitBank)
    const AMPHIBIAWEB_SOURCE_URL = 'https://amphibiaweb.org/species/{taxonID}';
    /* (Dec 18, 2026) TreatmentBank only, no other dataset: each trait's source stays its Plazi treatment page; its referenceID is the article
       the treatment is in, taken from its bibliographicCitation:
         - the DOI after "DOI:" (most rows); else the first DOI anywhere in it, e.g. in a link (http://dx.doi.org/10..., https://doi.org/10...,
           http://www.bioone.org/doi/abs/10..., or "URL: 10..."). When "DOI:" and a link give different DOIs, "DOI:" wins (reported).
           Cleaned: trailing . ) ] and a trailing /pdf, /epdf, /full, /abstract, /html or .full removed; one ending in "/" is broken and skipped.
           -> https://doi.org/[DOI], in the master sources.tsv's case when the master has it in another case (so it matches)
           An old-style (SICI) DOI keeps its ";2", e.g. 10.3161/1733-5329(2007)9[13:ANSOHC]2.0.CO;2.
         - no DOI: TreatmentB_[md5 of the citation] (the article probably has no DOI)
       source.tsv: each Plazi page, cited "Treatment for [scientificName] extracted from [bibliographicCitation]"; then each article, cited
       [bibliographicCitation] (a DOI found with more than one citation text keeps the first; reported). bibliographicCitation is used for
       these, then left out of trait.tsv (Dec 18, 2026): its text is in source.tsv (other datasets keep it: it's their only citation text;
       (Dec 28, 2026) except Brazilian Flora: see BRAZILIAN_FLORA_NAME).
       A DOI found with more than one citation text is checked with CrossRef/DataCite first (cached), and so are an old-style DOI cut short and
       (Dec 18, 2026) a DOI the master sources.tsv has with another citation text: see conv_tb_check_shared_dois(). */
    const TREATMENTBANK_NAME = 'TreatmentBank'; // the convert's [name] (from TreatmentBank_TraitBank_1_0.tar.gz; output folder TreatmentBank_TraitBank)
    /* (Dec 28, 2026) Brazilian Flora only: bibliographicCitation is left out of trait.tsv, as TreatmentBank's. Its text was the same on every
       row (the dataset's citation, from the connector), and source.tsv now cites each trait's source (its reflora page) with GBIF's citation
       for the dataset, from the row [Brazilian_Flora] of SOURCE_CITATIONS_FILE. The Data Managers (ContentImport #65): the references are
       dropped; each source link is cited with the GBIF citation. Without that row, the column is kept (a WARNING says so). */
    const BRAZILIAN_FLORA_NAME = 'Brazilian_Flora'; // the convert's [name] (from Brazilian_Flora_TraitBank_1_0.tar.gz; output folder Brazilian_Flora_TraitBank)
    private function conv_tb_finish_row(&$rec)
    {   // (Dec 18, 2026) a TreatmentBank trait row: its referenceID (the article, from bibliographicCitation), and its Plazi page's citation
        $cit = trim(preg_replace('/\s+/', ' ', (string) @$rec['bibliographicCitation']));
        if($cit === '') { $this->conv_tb_count['no citation']++; return; }
        if(!isset($this->conv_tb_cache[$cit])) $this->conv_tb_cache[$cit] = self::conv_tb_reference_id($cit); // array(id, how, more than one DOI?)
        list($id, $how, $more) = $this->conv_tb_cache[$cit];
        $this->conv_tb_count[$how]++;
        if($more) $this->conv_tb_count['differ']++;
        if(!isset($this->conv_tb_refs[$id])) $this->conv_tb_refs[$id] = $cit;
        elseif($this->conv_tb_refs[$id] !== $cit) $this->conv_tb_other[$id][$cit] = ''; // the same DOI with another citation text: the first is kept
        $rec['referenceID'] = self::conv_merge_values((string) @$rec['referenceID'], array($id));
        foreach(explode('|', (string) @$rec['source']) as $s) {
            if(($s = trim($s)) !== '' && !isset($this->conv_tb_srcs[$s])) $this->conv_tb_srcs[$s] = "Treatment for " . trim((string) @$rec['scientificName']) . " extracted from $cit";
        }
    }
    private function conv_tb_reference_id($citation)
    {   // (Dec 18, 2026) a TreatmentBank bibliographicCitation (normalised) -> array(referenceID, how: 'DOI:', 'link' or 'hash', more than one DOI in it?)
        $clean = function($d) {
            $d = preg_replace('/[.)\]]+$/', '', $d);
            $d = preg_replace('/(\/(pdf|epdf|full|abstract|html)|\.full)$/i', '', $d);
            return (substr($d, -1) === '/' || !preg_match('/^10\.\d{4,9}\/\S*[0-9A-Za-z]/', $d)) ? '' : $d; // broken: ends in "/", or no suffix
        };
        $doi = ''; $how = 'hash';
        // (Dec 18, 2026) an old-style (SICI) DOI keeps its ";2" (or ";2-X"), e.g. 10.3161/1733-5329(2007)9[13:ANSOHC]2.0.CO;2: any other ";" ends the DOI
        $re = '10\.\d{4,9}\/[^\s,;|]+(?:(?<=2\.0\.co);\d(?:-[0-9a-z])?)?';
        if(preg_match_all('/DOI:\s*(' . $re . ')/i', $citation, $m)) foreach($m[1] as $d) if(($d = $clean($d)) !== '') { $doi = $d; $how = 'DOI:'; break; }
        $all = array();
        if(preg_match_all('/' . $re . '/i', $citation, $m)) foreach($m[0] as $d) if(($d = $clean($d)) !== '') $all[strtolower($d)] = $d;
        if($doi === '' && $all) { $doi = reset($all); $how = 'link'; }
        if($doi === '') return array('TreatmentB_' . md5($citation), 'hash', false);
        unset($all[strtolower($doi)]);
        if($all) $this->conv_debug["TreatmentBank: bibliographicCitation with more than one DOI (used: the one after 'DOI:', else the first)"]["used $doi; also " . implode(', ', $all) . " -- $citation"] = '';
        return array(self::conv_tb_doi_id($doi), $how, (bool) $all);
    }
    private function conv_tb_doi_id($doi)
    {   // (Dec 18, 2026) a DOI -> its referenceID, https://doi.org/[DOI]: in the master sources.tsv's case when the master has it in another case,
        // else as this DOI was first found (one ID per DOI, whatever its case)
        $id = "https://doi.org/$doi";
        $master = $this->conv_tb_master_dois[self::conv_tb_doi_key($id)] ?? null;
        if($master !== null && $master !== $id) { $this->conv_debug["TreatmentBank: DOI written as in the master sources.tsv (other case)"]["$id -> $master"] = ''; $id = $master; }
        elseif($master === null) {
            $first = $this->conv_tb_doi_form[self::conv_tb_doi_key($id)] ?? null;
            if($first === null) $this->conv_tb_doi_form[self::conv_tb_doi_key($id)] = $id;
            elseif($first !== $id) { $this->conv_debug["TreatmentBank: DOI written as it was first found (other case)"]["$id -> $first"] = ''; $id = $first; }
        }
        return $id;
    }
    private function conv_tb_check_shared_dois($meta)
    {   /* (Dec 18, 2026) Before trait.tsv is written: a DOI found with more than one citation text (e.g. 10.1206/3756.2, on both "Got Males?: ...
           Triaeris" and "The Goblin Spider Genus Ischnothyreus ...") is checked, citation by citation, with Full Reference Search: the tool's own
           FullReferenceSearchAPI::find_DOI(), its strict checks and its cache (CrossRef's and DataCite's answers are kept for good, so a re-run
           asks them nothing new). Each citation (without its DOI and URL):
             - with that DOI: find_DOI() reads the DOI's CrossRef (or DataCite) record and scores how much of its title is in the citation.
               The citation is this DOI's article when it is 'matched' and its title score is at least TB_TITLE_MIN (75%) and within
               TB_TITLE_GAP (20 points) of the best citation of that DOI: find_DOI() alone accepts 50%, too little here, e.g. "The Goblin Spider
               Genus Ischnothyreus ..." scores 50% for 10.1206/3756.2 ("Got Males?: ... Genus Triaeris", 88%), and "New apodid species ..." 70%
               for 10.24199/j.mmv.2007.64.4 ("New cucumariid species ...", 100%). Not 90% or more: italics glued to the next word in Plazi's or
               CrossRef's text ("GenusTriaeris", "Cisbilamellatus") lower the score of right ones to 75-88%. Several citations can be one DOI's
               article: the same article written two ways, or the chapters of one book (e.g. Mammal Species of the World, Zenodo 10.5281/zenodo.7316519).
               A DOI neither CrossRef nor DataCite has is left out and the citation searched (find_DOI() does that): 'matched' -> that DOI.
             - else the citation is searched: 'matched' -> the article's own DOI (e.g. 10.1206/3759.2 for Ischnothyreus)
             - else: TreatmentB_[md5 of the citation], as for a citation without a DOI
           CrossRef or DataCite not reached ('error', 'stop'): the DOI is kept as it is; the report says so, and a re-run checks it.
           (Dec 18, 2026) Also a DOI with one citation text that the master sources.tsv has with another citation text (671 then): Plazi's DOI may be
           another article's, e.g. 10.11646/zootaxa.3098.1.1 ("Two new species of Theloderma ...", Zootaxa 3098: 1-20) on "A new species of
           Gracixalus ... Zootaxa 3125 (1): 22-38" (the master's citation is the right one). Its title can share many words with the right one
           (75% there), so for these the volume and first page are compared too: CrossRef's, when numbers, must be in the citation. If not, or the
           title is under 75%, the citation is searched: the same DOI again ('matched' or 'possible': e.g. Plazi's pages 181-190 for CrossRef's
           182-190) -> kept; another DOI 'matched' -> that one; else TreatmentB_. One neither CrossRef nor DataCite has is kept (the master has it:
           it can't be checked), unless the search matches another DOI.
           Results: conv_tb_cache (citation => referenceID), counted in conv_tb_check and listed in the report. */
        $by_doi = array();
        foreach(self::conv_table_rows($meta) as list($line, $rec)) {
            if((string) @$rec['parentMeasurementID'] !== '') continue;
            $cit = trim(preg_replace('/\s+/', ' ', (string) @$rec['bibliographicCitation']));
            if($cit === '') continue;
            if(!isset($this->conv_tb_cache[$cit])) $this->conv_tb_cache[$cit] = self::conv_tb_reference_id($cit);
            $id = $this->conv_tb_cache[$cit][0];
            if(strpos($id, 'https://doi.org/') === 0) $by_doi[$id][$cit] = '';
        }
        $shared = array_filter($by_doi, fn($c) => count($c) > 1);
        // (Dec 18, 2026) also an old-style (SICI) DOI cut short: its <...> or [...] part lost in Plazi's text, e.g. 10.1206/0003-0090(2005)2912.0.CO;2
        // (really 10.1206/0003-0090(2005)291<0001:...>2.0.CO;2): it doesn't resolve, so the same check finds the real one (find_DOI() searches the citation)
        $cut = array_filter($by_doi, fn($c, $id) => count($c) == 1 && preg_match('/2\.0\.co(;\d.*)?$/i', $id) && !preg_match('/[\[<]|%3C/i', $id), ARRAY_FILTER_USE_BOTH);
        // (Dec 18, 2026) also a DOI with one citation text that the master sources.tsv has with another citation text (see above)
        $in_master = array_filter($by_doi, function($c, $id) use ($cut) {
            $m = $this->conv_tb_master_cits[self::conv_tb_doi_key($id)] ?? null;
            return count($c) == 1 && !isset($cut[$id]) && $m !== null && $m !== (string) array_key_first($c);
        }, ARRAY_FILTER_USE_BOTH);
        $this->conv_tb_check['DOIs'] = count($shared); $this->conv_tb_check['cut'] = count($cut); $this->conv_tb_check['master'] = count($in_master);
        $shared = $shared + $cut + $in_master;
        $this->conv_tb_check['citations'] = array_sum(array_map('count', $shared));
        if(!$shared) return;
        echo "\nTreatmentBank: " . $this->conv_tb_check['DOIs'] . " DOIs found with more than one citation text, " . $this->conv_tb_check['cut'] . " old-style DOIs cut short and "
           . $this->conv_tb_check['master'] . " DOIs the master sources.tsv has with another citation text; checking their "
           . number_format($this->conv_tb_check['citations']) . " citations with CrossRef/DataCite (Full Reference Search; cached answers are used, new ones kept)...\n";
        $frs = new FullReferenceSearchAPI(array()); // its defaults, as the tool (author/title checks, DataCite on)
        $topic = "TreatmentBank: DOI found with more than one citation text, an old-style DOI cut short, or a DOI the master has with another citation text, checked with CrossRef/DataCite";
        $this->conv_tb_stopped = false; $done = 0;
        $find = function($text) use ($frs) { // find_DOI(), or a 'stop' for the rest of the run once CrossRef has asked us to slow down
            if($this->conv_tb_stopped) return array('status' => 'stop');
            $r = $frs->find_DOI($text);
            if(($r['status'] ?? '') === 'stop') $this->conv_tb_stopped = true;
            return $r;
        };
        $details = function($r, $base) { // (Dec 18, 2026) a master DOI: CrossRef's volume and first page, when numbers, must be in the citation. '' or what isn't
            $w = array_flip(preg_split('/[^0-9a-z]+/u', mb_strtolower($base), -1, PREG_SPLIT_NO_EMPTY));
            $bad = array();
            $vol = trim((string) @$r['crossref_volume']);                    if(ctype_digit($vol) && !isset($w[$vol])) $bad[] = "volume $vol";
            $fp = trim(explode('-', (string) @$r['crossref_page'])[0]);      if(ctype_digit($fp) && !isset($w[$fp]))   $bad[] = "first page $fp";
            return $bad ? implode(' and ', $bad) . " (CrossRef) not in the citation" : '';
        };
        foreach($shared as $id => $cits) {
            $doi = rawurldecode(substr($id, strlen('https://doi.org/'))); // (Dec 18, 2026) decoded: the master writes some as ...2.0.co%3B2, which CrossRef wouldn't find
            $one = isset($in_master[$id]); // (Dec 18, 2026) a master DOI with one citation text: volume and first page compared too; unregistered: kept
            $checked = array(); // citation => array(base, find_DOI's result with the DOI, its title score or null)
            foreach(array_keys($cits) as $cit) {
                $done++; if($done % 25 == 0) echo " " . $done;
                $base = trim(preg_replace('/,\s*(DOI|URL):.*$/s', '', $cit), " ,.");
                $r = $find("$base, DOI: $doi");
                $score = preg_match('/title=[^(;]*\((\d+)%\)/', (string) @$r['checks'], $m) ? $m[1] / 100 : null; // e.g. "doi=in the citation, in CrossRef title=OK (88%)"
                $checked[$cit] = array($base, $r, $score);
            }
            $mine = fn($r) => ($r['status'] ?? '') === 'matched' && strtolower((string) @$r['DOI']) === strtolower($doi); // find_DOI() gave this DOI
            $scores = array(); foreach($checked as list($b, $r, $sc)) if($mine($r) && $sc !== null) $scores[] = $sc;
            $best = $scores ? max($scores) : null;
            foreach($checked as $cit => list($base, $r, $score)) {
                $differs = ($one && $mine($r)) ? $details($r, $base) : '';
                if($mine($r) && $differs === '' && ($score === null || ($score >= self::TB_TITLE_MIN && $score >= $best - self::TB_TITLE_GAP))) {
                    $this->conv_tb_check['this DOI']++;
                    $this->conv_debug[$topic]["$id -- this DOI's article (title " . ($score === null ? 'not compared' : round(100 * $score) . "%") . "): $cit"] = '';
                    continue;
                }
                $why = $mine($r) ? "title " . ($score === null ? 'not compared' : round(100 * $score) . "%") . ($one ? '' : ", best " . round(100 * $best) . "%") . ($differs !== '' ? ", $differs" : '')
                                 : ((string) @$r['status'] . ($score !== null ? ", title " . round(100 * $score) . "%" : ''));
                if($one && str_contains((string) @$r['text_changes'], 'neither CrossRef nor DataCite has it') && !in_array($r['status'] ?? '', array('matched', 'stop', 'error'))) {
                    $this->conv_tb_check['unregistered']++; // (Dec 18, 2026) find_DOI() searched the citation without it: nothing matched
                    $this->conv_debug[$topic]["$id -- kept: neither CrossRef nor DataCite has this DOI, so it can't be checked (the master has it): $cit"] = '';
                    continue;
                }
                if(!in_array($r['status'] ?? '', array('stop', 'error')) && !(($r['status'] ?? '') === 'matched' && !$mine($r))) $r = $find($base); // searched, unless find_DOI() already found another DOI
                $status = (string) ($r['status'] ?? '');
                if($status === 'stop' || $status === 'error') {
                    $this->conv_tb_check['not checked']++;
                    $this->conv_debug[$topic]["$id -- not checked (CrossRef/DataCite not reached; re-run): $cit"] = '';
                    continue;
                }
                $same = (string) @$r['DOI'] !== '' && self::conv_tb_doi_key('https://doi.org/' . $r['DOI']) === self::conv_tb_doi_key($id);
                if($same && ($status === 'matched' || ($one && $status === 'possible'))) { // (Dec 18, 2026) a master DOI: 'possible' too (e.g. a page differs)
                    $this->conv_tb_check['this DOI']++; $this->conv_debug[$topic]["$id -- this DOI's article (found again by searching, $status; $why): $cit"] = ''; continue;
                }
                if($status === 'matched' && (string) @$r['DOI'] !== '') {
                    $new = self::conv_tb_doi_id((string) $r['DOI']);
                    $this->conv_tb_cache[$cit] = array($new, 'crossref', $this->conv_tb_cache[$cit][2]);
                    $this->conv_tb_check['own DOI']++;
                    $this->conv_debug[$topic]["$id -- another article ($why); its own DOI $new (\"" . mb_substr((string) @$r['crossref_title'], 0, 100) . "\"): $cit"] = '';
                    continue;
                }
                $this->conv_tb_cache[$cit] = array('TreatmentB_' . md5($cit), 'crossref hash', $this->conv_tb_cache[$cit][2]);
                $this->conv_tb_check['no DOI']++;
                $this->conv_debug[$topic]["$id -- another article ($why); no DOI of its own found ($status), so TreatmentB_" . md5($cit) . ": $cit"] = '';
            }
        }
        echo "\n";
    }
    const TB_TITLE_MIN = 0.75; // (Dec 18, 2026) conv_tb_check_shared_dois(): a citation is a shared DOI's article only with a title score this high...
    const TB_TITLE_GAP = 0.20; // ...and at most this far below the best citation of that DOI
    private static function conv_tb_doi_key($id)
    {   // (Dec 18, 2026) a DOI referenceID compared without case and percent-encoding: the master has both ...2.0.CO;2 and ...2.0.CO%3B2, < and %3C
        return strtolower(rawurldecode($id));
    }
    private function conv_tb_read_master_dois()
    {   // (Dec 18, 2026) the master sources.tsv's DOI identifiers: lower case => as written there (and their citations, in conv_tb_master_cits)
        $out = array();
        $file = @glob(rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/22776838_*/input_files/sources.tsv")[0];
        if(!$file || !($h = fopen($file, 'r'))) return $out;
        while(($row = fgets($h)) !== false) {
            $p = explode("\t", $row, 3);
            $id = trim((string) $p[0]);
            if(stripos($id, 'https://doi.org/') !== 0) continue;
            $out[self::conv_tb_doi_key($id)] = $id;
            $this->conv_tb_master_cits[self::conv_tb_doi_key($id)] = trim(preg_replace('/\s+/', ' ', (string) @$p[1])); // (Dec 18, 2026) for conv_tb_check_shared_dois()
        }
        fclose($h);
        return $out;
    }
    // (Dec 1, 2026) in git; columns: name, source_citation. (Jan 2, 2027) and an optional 3rd, based_from: where the citation comes from (e.g. the
    // source's "how to cite" page), for people only; not read. It is the only copy: the one in unmappable_reference_identifiers/source_citations/ is gone.
    const SOURCE_CITATIONS_FILE = 'update_resources/connectors/files/legacy_dwca_source_citations.tsv';
    private function conv_lookup_source_citation($name)
    {   // (Dec 1, 2026) this dataset's citation for its MoF source values: the row whose "name" is the convert's [name] (the output folder's
        // [name]_TraitBank), e.g. 13318109_AmphibiaWeb or FishBase. No row: '' (the source values aren't in source.tsv; the report says so).
        // A malformed file stops the run here, before the output folder is touched.
        $this->conv_name = $name;
        $file = dirname(__FILE__) . "/../../" . self::SOURCE_CITATIONS_FILE;
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if($lines === false) exit("\nERROR: Cannot read [" . self::SOURCE_CITATIONS_FILE . "] (the citations for the MoF's source values).\n");
        $found = array();
        foreach($lines as $i => $line) {
            $line = rtrim($line, "\r");
            if($i == 0 || trim($line) === '') continue; // header, blank line
            $tmp = explode("\t", $line);
            if(count($tmp) < 2 || count($tmp) > 3) exit("\nERROR: " . self::SOURCE_CITATIONS_FILE . " line " . ($i+1) . ": needs 2 or 3 tab-separated columns (name, source_citation, based_from): [$line]\n");
            $key = trim($tmp[0]);
            if(isset($found[$key])) exit("\nERROR: " . self::SOURCE_CITATIONS_FILE . " line " . ($i+1) . ": name [$key] is already on line " . $found[$key] . ".\n");
            if(trim($tmp[1]) === '') exit("\nERROR: " . self::SOURCE_CITATIONS_FILE . " line " . ($i+1) . ": blank source_citation for [$key].\n");
            $found[$key] = $i + 1;
            if($key === $name) $text = $tmp[1];
        }
        return isset($text) ? self::conv_source_citation($text) : '';
    }
    private function conv_source_citation($text)
    {   // (Dec 1, 2026) a citation from SOURCE_CITATIONS_FILE with its date filled in: "DD MMM YYYY" -> the run date, e.g. 1 Dec 2026; "MM/YYYY" -> month/year, e.g. 12/2026
        // (FishBase); any other "YYYY" -> the year, e.g. 2026. strtr() replaces the longest placeholder first, and never inside what it put in.
        // (Dec 28, 2026) the rows now have fixed dates (the ones already in use), not placeholders: the access date belongs to the version of the data,
        // not to the run, so a re-run of the same data gives the same citation and changes no master row. With a new version of a dataset's data,
        // change its row's version and date, run the convert, then update the master in place ("replace_existing_YN": 1). Placeholders still work.
        $text = trim(preg_replace('/\s+/', ' ', $text)); // one line: no tabs or line breaks inside a field
        return strtr($text, array('DD MMM YYYY' => date('j M Y'), 'MM/YYYY' => date('m/Y'), 'YYYY' => date('Y')));
    }
    const ARCHIVE_TYPES = array('.tar.gz', '.tgz', '.zip'); // supported Zenodo file types; ".tar.gz" and ".zip" as "file_type"
    private function archive_type($file)
    {   // e.g. Archive.zip -> ".zip", x.TAR.GZ -> ".tar.gz", x.tgz -> ".tar.gz"; false if not an archive
        foreach(self::ARCHIVE_TYPES as $type) {
            if(str_ends_with(strtolower($file), $type)) return $type == '.tgz' ? '.tar.gz' : $type;
        }
        return false;
    }
    private function pick_archive_file($paths)
    {   // the downloaded file to save as the final version: the only file, or else the only archive (.zip, .tar.gz, .tgz)
        if(count($paths) == 1) return reset($paths);
        $archives = array_values(array_filter($paths, fn($p) => self::archive_type($p)));
        if(count($archives) == 1) return $archives[0];
        echo "\nThe Zenodo record has " . number_format(count($archives)) . " archive files among its " . number_format(count($paths)) . " files:\n - " . implode("\n - ", $paths) . "\n";
        return false;
    }
    function remove_fishbase_year_zero()
    {   /* (Dec 3, 2026) FishBase's citations have a '0' where the year should be, right after the authors: "Trewavas, E.0 Tilapiine fishes ...".
           Full Reference Search already left it out of what it sends to CrossRef; this removes it from the DwCA itself, so the citations that reach the
           Sources list and the Data Managers are clean. Only reference.tab's full_reference changes (the rule: FullReferenceSearchAPI::fishbase_year_zero_fix());
           its identifier and uri stay as they are (the MoF, media and taxa point to the identifier), and every other file is kept byte for byte.
           fishbase.tar.gz can't be made again (42.php's source file is no longer available), so the archive itself is fixed.
             php process_legacy_dwca.php _ '{"task": "remove_fishbase_year_zero", "source": "fishbase.tar.gz"}'              (preview: counts and examples, changes nothing)
             php process_legacy_dwca.php _ '{"task": "remove_fishbase_year_zero", "source": "fishbase.tar.gz", "apply": 1}'  (fixes it; backup: fishbase.tar.gz.bak_YYYYmmdd)
           "source": a .tar.gz in CONTENT_RESOURCE_LOCAL_PATH. A second run finds no '0' and changes nothing. Exit code 1 on an error. */
        $fail = function($msg, $temp_dir = '') { echo "\nERROR: $msg Nothing was changed.\n"; if($temp_dir !== '' && is_dir($temp_dir)) recursive_rmdir($temp_dir); exit(1); };
        $source = trim((string) ($this->param['source'] ?? ''));
        $apply = !empty($this->param['apply']);
        if($source === '') $fail("Give \"source\", the DwCA's file name, e.g. \"source\": \"fishbase.tar.gz\".");
        if(!preg_match('/^[A-Za-z0-9_.-]+\.tar\.gz$/', $source)) $fail("\"source\" [$source] must be a .tar.gz file name only (no folder), e.g. \"source\": \"fishbase.tar.gz\".");
        $dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/"; $file = $dir . $source;
        if(!is_file($file)) $fail("[$file] not found.");
        echo "\nFishBase's stray '0' in the citations of [$file] (" . number_format(filesize($file)) . " bytes, " . date("Y-m-d H:i", filemtime($file)) . "): "
           . ($apply ? "FIXING it (\"apply\": 1)." : "PREVIEW only, nothing is changed (add \"apply\": 1 to fix it).") . "\n";

        $temp_dir = $dir . "remove_fishbase_year_zero_" . getmypid() . "/";
        if(is_dir($temp_dir)) recursive_rmdir($temp_dir);
        if(!mkdir($temp_dir, 0775, true)) $fail("Cannot create folder [$temp_dir].");
        echo "Unpacking...\n";
        exec("tar -xzf " . escapeshellarg($file) . " -C " . escapeshellarg($temp_dir) . " 2>&1", $output, $exit_code);
        if($exit_code !== 0) $fail("Cannot extract [$file]: " . implode(" ", $output), $temp_dir);
        $ref_file = $temp_dir . "reference.tab";
        if(!is_file($ref_file)) $fail("No reference.tab at the top of [$source].", $temp_dir);

        // reference.tab, line by line (no quoting), so every other byte stays as it is
        $in = fopen($ref_file, 'r'); $out_file = $ref_file . ".new"; $out = fopen($out_file, 'w');
        $header_line = fgets($in); fwrite($out, $header_line);
        $header = explode("\t", rtrim(preg_replace('/^\xEF\xBB\xBF/', '', $header_line), "\r\n"));
        $col = false; foreach($header as $i => $h) if(strtolower(basename(str_replace('#', '/', trim($h)))) === 'full_reference') { $col = $i; break; }
        if($col === false) { fclose($in); fclose($out); $fail("reference.tab has no full_reference column. Its columns: [" . implode(", ", $header) . "].", $temp_dir); }
        $n = array('rows' => 0, 'changed' => 0, 'unchanged' => 0); $examples = array(); $unchanged = array(); $kinds = array();
        while(($line = fgets($in)) !== false) {
            if(trim($line) === '') { fwrite($out, $line); continue; }
            $n['rows']++;
            $eol = preg_match('/\r?\n$/', $line, $e) ? $e[0] : ''; $f = explode("\t", substr($line, 0, strlen($line) - strlen($eol)));
            $old = (string) ($f[$col] ?? '');
            $new = FullReferenceSearchAPI::fishbase_year_zero_fix($old, $found);
            if($new !== $old) {
                $n['changed']++; $f[$col] = $new;
                $k = preg_replace('/\p{Lu}/u', 'A', preg_replace('/\p{Ll}+/u', 'a', $found)); $kinds[$k] = ($kinds[$k] ?? 0) + 1; // e.g. "E.0" -> "A.0", "Ruwet0" -> "Aa0"
                if(count($examples) < 5 || ($kinds[$k] == 1 && count($examples) < 12)) $examples[] = array($old, $new);
            }
            else { $n['unchanged']++; if(count($unchanged) < 200) $unchanged[] = $old; }
            fwrite($out, implode("\t", $f) . $eol);
        }
        fclose($in); fclose($out);
        echo "\nreference.tab: " . number_format($n['rows']) . " citations; " . number_format($n['changed']) . " with the '0' (removed" . ($apply ? "" : " in the preview") . "); "
           . number_format($n['unchanged']) . " without it (kept as they are).\n";
        if($examples) { echo "\nExamples (before -> after):\n"; foreach($examples as $x) echo "  " . mb_substr($x[0], 0, 110) . "\n  -> " . mb_substr($x[1], 0, 110) . "\n\n"; }
        if($unchanged) { echo "Citations without the '0'" . ($n['unchanged'] > 200 ? " (the first 200)" : "") . ", kept as they are (most give their year):\n"; foreach($unchanged as $t) echo "  " . mb_substr($t, 0, 150) . "\n"; }

        if(!$apply || $n['changed'] == 0) {
            recursive_rmdir($temp_dir);
            echo "\n" . ($n['changed'] == 0 ? "Nothing to fix: [$source] has no FishBase '0' left. Nothing was changed." : "Preview only: nothing was changed. To fix it, run again with \"apply\": 1.") . "\n";
            return $n;
        }
        if(!rename($out_file, $ref_file)) $fail("Cannot write the new reference.tab.", $temp_dir);
        echo "\nPacking...\n";
        $part = $file . ".part"; if(is_file($part)) unlink($part); // never leave a half-written archive
        $output = array();
        exec("tar -czf " . escapeshellarg($part) . " -C " . escapeshellarg($temp_dir) . " . 2>&1", $output, $exit_code);
        recursive_rmdir($temp_dir);
        if($exit_code !== 0) { if(is_file($part)) unlink($part); $fail("Cannot pack the new archive: " . implode(" ", $output)); }
        $backup = $file . ".bak_" . date("Ymd");
        if(is_file($backup)) $backup = $file . ".bak_" . date("Ymd_His");
        if(!copy($file, $backup)) { unlink($part); $fail("Cannot make the backup [$backup]."); }
        touch($backup, filemtime($file));
        if(!rename($part, $file)) { unlink($part); $fail("Cannot replace [$file] (the backup [$backup] was made)."); }
        chmod($file, 0644);
        echo "Done: [$file] (" . number_format(filesize($file)) . " bytes): " . number_format($n['changed']) . " citations fixed.\n"
           . "Backup of the old one: [$backup]\n"
           . "The archives made from it (e.g. fishbase-with-hC, FishBase_TraitBank_1_0.tar.gz) get the fixed citations when they're made again from it.\n";
        return $n;
    }
    private function save_final_version($source, $final, $file_type, $temp_dir)
    {   // $source (e.g. .zip) -> $final (e.g. .tar.gz): copied if same type, else converted (files at the top of the archive, as in our other DwCA .tar.gz files)
        if(!in_array($file_type, array('.tar.gz', '.zip'))) { echo "\n\"file_type\" [$file_type] not supported: use \".tar.gz\" or \".zip\".\n"; return false; }
        if(!($source_type = self::archive_type($source))) { echo "\nDownloaded file [" . basename($source) . "] isn't a .zip or .tar.gz, cannot convert it to [$file_type].\n"; return false; }
        // nothing to do if the final version was made from this same download (a new download is newer)
        if(is_file($final) && filesize($final) > 0 && filemtime($final) >= filemtime($source)) {
            echo "\nFinal version already up to date, no change: [$final]\n";
            return true;
        }
        $part = $final . ".part"; // never leave a half-written final version
        if($source_type == $file_type) {
            $ok = copy($source, $part);
            echo "\nSame type as Zenodo's file [" . basename($source) . "]: copied, no conversion.\n";
        }
        else {
            // extract to a fresh temp folder, without Mac junk (__MACOSX/, ._ files), then pack as $file_type
            if(is_dir($temp_dir)) recursive_rmdir($temp_dir);
            if(!mkdir($temp_dir, 0775, true)) { echo "\nCannot create folder [$temp_dir]\n"; return false; }
            if($source_type == '.zip') $cmd = "unzip -q -o " . escapeshellarg($source) . " -x '__MACOSX/*' '*/.DS_Store' '.DS_Store' -d " . escapeshellarg($temp_dir);
            else                       $cmd = "tar -xzf " . escapeshellarg($source) . " -C " . escapeshellarg($temp_dir) . " --exclude='__MACOSX' --exclude='._*' --exclude='.DS_Store'";
            exec("$cmd 2>&1", $output, $exit_code);
            if($exit_code !== 0) { echo "\nCannot extract [$source]:\n" . implode("\n", $output) . "\n"; recursive_rmdir($temp_dir); return false; }
            if(is_file($part)) unlink($part);
            if($file_type == '.tar.gz') $cmd = "tar -czf " . escapeshellarg($part) . " -C " . escapeshellarg($temp_dir) . " .";
            else                        $cmd = "cd " . escapeshellarg($temp_dir) . " && zip -q -r -X " . escapeshellarg($part) . " .";
            $output = array();
            exec("$cmd 2>&1", $output, $exit_code);
            $ok = ($exit_code === 0);
            if(!$ok) echo "\nCannot pack [$part]:\n" . implode("\n", $output) . "\n";
            else echo "\nConverted [" . basename($source) . "] ($source_type) to $file_type.\n";
            recursive_rmdir($temp_dir);
        }
        if(!$ok || !rename($part, $final)) { if(is_file($part)) unlink($part); return false; }
        chmod($final, 0644);
        echo "Final version saved: [$final] (" . number_format(filesize($final)) . " bytes)\n";
        return true;
    }
}
?>