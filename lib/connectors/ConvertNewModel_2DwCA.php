<?php
namespace php_active_record;
/* Library that processes the Zenodo TraitBank datasets and converts it to DwCA
These ff. workspaces work together:
- generate_higherClassification_8.code-workspace
- DHConnLib_8.code-workspace
- GNParserAPI_8.code-workspace
- DwCA_MatchTaxa2DH.code-workspace
- UseEOLidInTaxon.code-workspace
- GenerateCSV_4EOLNeo4j.code-workspace (replaced by below)
- GenerateCSV_NewModel-workspace (new)
- GenerateTB_FilesAPI.code-workspace

contributor_uri	compiler_uri	determined_by_uri
---------------------------------------------------- below are prompts used:
update our sh/import_append_data.sh, that is if these nodes are not available: 'Resource.csv', 'Page.csv', 'Term.csv', 'AppUser.csv', 'VernacularPageID.csv', 'AuditEvent.csv', 'AppSettings.csv'
then ignore and move to the next node.
Also if these edges are not available: 'PARENT.csv', 'PARENT_TERM.csv', 'SYNONYM_OF.csv'
then ignore and move to the next edge.
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
general question: eventually the graph Neo4j database and this codebase will be deployed to production in a Kubernetes cluster. 
Will I be able to run these sh files: import_dataset.sh, import_append_dataset.sh and the others in a K8s cluster ?
----------------------------------------------------
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class ConvertNewModel_2DwCA extends ZenodoTraitBankAPI
{
    function __construct($archive_builder, $param) {
        $this->param = $param;

        $this->resource_id = @$param['resource_id']; //when calling just a function in this lib. Thus we put @ in $param['resource_id'].
        $this->archive_builder = $archive_builder;

        $this->download_options = array('resource_id' => 'neo4j_tb', 'cache' => 1, 'download_wait_time' => 1000000, 'expire_seconds' => 60*60*24*1, 'timeout' => 60*3, 'download_attempts' => 1, 'delay_in_minutes' => 1);
        $this->debug = array();
        // $this->urls['raw predicates'] = 'https://github.com/eliagbayani/EOL-connector-data-files/raw/refs/heads/master/neo4j_tasks/raw_predicates.tsv'; //obsolete
        $this->files['predicates'] = CONTENT_RESOURCE_LOCAL_PATH."reports/predicates.tsv";
        // self::initialize_folders($this->resource_id); //exit("\nstop muna ito...\n"); not needed here I suppose
        $this->files['EOL resources'] = 'https://raw.githubusercontent.com/eliagbayani/EOL-connector-data-files/refs/heads/master/EOL/resources.csv'; //old
        $this->files['EOL resources'] = 'https://github.com/eliagbayani/EOL-connector-data-files/raw/refs/heads/master/EOL/TraitBank_datasets.csv'; //new
        $this->is_first_resourceYN = ($this->resource_id == '23067562') ? true: false;

        $dir = DOC_ROOT . $GLOBALS['MAIN_CACHE_PATH'] . 'zenodo/';
        if(!is_dir($dir)) mkdir($dir);

        $this->main_datasets = array('Terms_conceptID' => 22776577, 'References_conceptID' => 22776838, 'DH_conceptID' => 22776209);
        /*  22776577 - Terms: Data vocabulary for trait records.
            22776838 - References: Scientific works cited by trait records
            22776209 - TraitBank Reference Hierarchy Version 0.9: Names and taxonomic relationships to support the new TraitBank information architecture.            
        */
    }
    public $source_occ = array();      // (Dec 22, 2026) the Data Managers' occurrences file, by occurrenceID: see load_source_occurrences()
    public $source_occ_file = '';
    public $occ_filled = array();      // (Dec 22, 2026) for generate_TB_files: measurementID => the fields its occurrence row filled
    public $master_sources_file = ''; // (Dec 9, 2026) the master sources.tsv this run checked against
    public $undefined_refs_line = ''; // (Dec 7, 2026) see undefined_refs_summary()
    private function initialize($concept_id)
    {}
    function convert_2DwCA($concept_id) 
    {
        $this->do_zenodo_stuff($concept_id);
        if(@$this->param['task'] == 'download_only') { echo "\nTask is to download dataset ($concept_id) only. Done.\n"; return; }
        self::initialize($concept_id);
        //step 1
        if (!($taxon_file = $this->get_generic_file_path($concept_id, 'taxon'))) exit("\nERROR: No taxon.tsv\n");
        else {
            self::start_duplicate_check('compile_taxon_info_from_taxon_file', 'taxonID'); // (Dec 7, 2026) duplicate taxonIDs
            self::process_table($taxon_file, 'compile_taxon_info_from_taxon_file'); //1st source
            self::report_duplicate_ids($taxon_file, 'taxonID', null); // all the taxon file's columns
        }
        if (!($traits_file = $this->get_generic_file_path($concept_id, 'traits'))) exit("\nERROR: No traits.tsv\n");
        else self::process_table($traits_file, 'compile_taxon_info_from_traits_file'); //2nd source

        //step 2
        self::write_taxon_ext(); //this will use the output of the 2 previous steps

        //step 2.1
        self::initialize_references_info();

        //step 2.2 (Dec 22, 2026) the Data Managers' occurrences file, if the dataset has one: its fields go with the trait rows it links to
        self::load_source_occurrences($concept_id);

        //step 3
        if (!($traits_file = $this->get_generic_file_path($concept_id, 'traits'))) exit("\nERROR: No traits.tsv\n");
        else {
            self::start_duplicate_check('build_mof_and_occurrences_array', 'measurementID'); // (Dec 7, 2026) duplicate measurementIDs
            self::process_table($traits_file, 'build_mof_and_occurrences_array');
            self::report_duplicate_ids($traits_file, 'measurementID', array('taxonID', 'scientificName', 'measurementType', 'measurementValue', 'measurementUnit', 'source', 'referenceID'));
        }

        print_r($this->debug['counts']);
        self::source_occurrences_summary(); // (Dec 22, 2026)

        $this->archive_builder->finalize(true);
        // (Dec 8, 2026) the report goes to the dataset's own debug/ folder, e.g. TB_files/23072529_Algae_TraitBank/debug/ (was the resources folder root);
        // References Maintenance (ReferenceMaintenanceAPI::get_all_UndefinedRefIDs_files()) reads it there
        $this->move_old_debug_files($concept_id, 'UndefinedRefIDs'); //old reports in the resources folder root
        $this->undefined_refs_folder = $this->get_dataset_debug_folder($concept_id) ?: rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/'); //can't resolve: the old location
        // (Dec 9, 2026) when this run was, and the master it was checked against; (Dec 10, 2026) written by start_print_debug() itself.
        // (Dec 14, 2026) only when something is listed; otherwise no file, and the dataset's older UndefinedRefIDs reports are deleted
        Functions::start_print_debug(@$this->debug['referenceIDs'], $concept_id.'_UndefinedRefIDs', $this->undefined_refs_folder, self::undefined_refs_header_lines($concept_id));
        $this->undefined_refs_line = self::undefined_refs_summary($concept_id); // (Dec 7, 2026) also printed again at the very end of the run
        echo "\n" . $this->undefined_refs_line . "\n";
    }
    private function undefined_refs_report_file($concept_id)
    {   // this run's report: the dataset's debug/ folder (set in convert_2DwCA()), same name as Functions::start_print_debug() gives it
        $folder = @$this->undefined_refs_folder ?: rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/');
        return "$folder/{$concept_id}_UndefinedRefIDs_debug_" . date('Y-m-d') . ".txt";
    }
    private function undefined_refs_header_lines($concept_id)
    {   /* (Dec 9, 2026) The first lines of the report: when this run was, and which master it was checked against, so an old report can be told
           apart from the current state (the master may change after the run, e.g. new citations from the Data Managers). Written even when nothing
           is missing (then the report is only these lines), so the newest report of a dataset is always its latest run's.
           References Maintenance reads only the "=====" sections below these lines (save_unique_referenceIDs_2tsv()). */
        // (Dec 10, 2026) returns the lines (the Run line is added by Functions::report_header()). Before, they were put on top of the file
        // after start_print_debug(), which wrote nothing when nothing was missing, so a same-day earlier report kept its old body.
        $ids  = array_keys($this->debug['referenceIDs']['undefined referenceID'] ?? array());
        $n    = count(array_filter($ids, fn($id) => trim((string) $id) !== '' && trim((string) $id) !== '#N/A'));
        $master = $this->master_sources_file;
        $rows   = ($master && is_file($master)) ? max(0, count(file($master, FILE_SKIP_EMPTY_LINES)) - 1) : null;
        $record_file = CONTENT_RESOURCE_LOCAL_PATH . "TB_files/" . $this->main_datasets['References_conceptID'] . ".record_id";
        $record = is_file($record_file) ? trim(file_get_contents($record_file)) : '';
        return array("Dataset: $concept_id",
                     "Checked against: master sources.tsv, " . ($rows === null ? "rows unknown" : number_format($rows) . " rows") . ($record !== '' ? " (our copy of Zenodo record $record)" : ''),
                     "Result: " . number_format($n) . " identifier" . ($n == 1 ? '' : 's') . " not in the master sources.tsv",
                     "This is a snapshot of this run. The master may have changed since; for what is missing now, use References Maintenance:",
                     "[Check the unmappable list against the datasets (preview)].");
    }
    private function undefined_refs_summary($concept_id)
    {   /* (Dec 7, 2026) one line: how many referenceID / source / contributor values of this run are not in the master sources.tsv
           (exact match), i.e. the candidates for the unmappable list, and the file that lists them, e.g.
           "37 identifiers not in the master sources.tsv: see [.../TB_files/23073330_Botany_Lite_TraitBank/debug/23073330_UndefinedRefIDs_debug_2026-12-07.txt]" */
        $ids  = array_keys($this->debug['referenceIDs']['undefined referenceID'] ?? array());
        $real = array_values(array_filter($ids, fn($id) => trim((string) $id) !== '' && trim((string) $id) !== '#N/A'));
        $na   = count($ids) - count($real); // placeholders such as #N/A: not candidates
        $file = self::undefined_refs_report_file($concept_id); // (Dec 8, 2026) the dataset's debug/ folder
        if(!$ids) return "References: all identifiers (referenceID, source, contributor) are in the master sources.tsv (no report written)"; // (Dec 14, 2026) no file when nothing is missing
        $line = number_format(count($real)) . " identifier" . (count($real) == 1 ? '' : 's') . " not in the master sources.tsv";
        if($na) $line .= ", plus $na placeholder" . ($na == 1 ? '' : 's') . " (#N/A or blank)";
        return "References: $line: see [$file]";
    }
    function process_table($label_tsv_file, $what)
    {
        echo "\nprocess_table: [$what] [$label_tsv_file]...\n"; $i = 0;
        foreach(new FileIterator($label_tsv_file) as $line => $row) { $i++;
            if(($i % 500000) == 0) echo "\n".number_format($i)." - ";
            if(!$row) continue;
            $tmp = explode("\t", $row);
            $rec = array(); $k = 0;
            if($i == 1) { $fields = $tmp; continue; }
            foreach($fields as $field) {
                $field = $this->small_field($field);
                if(!$field) continue;
                $rec[$field] = @$tmp[$k]; //echo "\n<-".$rec[$field].'|'.$tmp[$k]."->";
                $k++;
            }
            if(@$this->dup_check['what'] === $what) { // (Dec 7, 2026) line numbers of each ID (measurementID, taxonID), for report_duplicate_ids()
                $id = trim((string) @$rec[$this->dup_check['field']]);
                if($id === '') $this->dup_check['blank']++;
                elseif(isset($this->dup_check['first'][$id])) $this->dup_check['dups'][$id][] = $i;
                else $this->dup_check['first'][$id] = $i;
            }
            if($what == 'compile_taxon_info_from_taxon_file') { //print_r($rec); exit("\nstopx 1\n");
                /*Array(
                    [taxonID] => Camellia sinensis
                    [scientificName] => Camellia sinensis
                    [taxonKey] => 
                    [genus] => 
                    [family] => 
                    [class] => 
                    [phylum] => 
                    [kingdom] => 
                    [higherClassification] => Archaeplastida
                )*/
                if(isset($rec['taxonKey'])) {
                    $rec['old_taxonKey'] = $rec['taxonKey'];
                }
                $taxonID = $rec['taxonID']; //md5(trim($rec['taxonID'].$rec['scientificName']));
                $this->taxon[$taxonID] = $rec;
            }
            elseif($what == 'compile_taxon_info_from_traits_file') { //print_r($rec); exit;
                /*Array( only fields that are tax concerned
                    [taxonID] => Remipedia
                    [scientificName] => Remipedia
                    [taxonKey] => 
                    [infer] => TRUE
                    [exclude] =>  
                )*/ 
                $fields_2combine = array('scientificName', 'taxonKey', 'infer', 'exclude'); //haven't encountered taxonMap yet
                $taxonID = $rec['taxonID'];
                if($t = @$this->taxon[$taxonID]) { //let us combine values
                    foreach($fields_2combine as $field) {
                        if(!isset($rec[$field])) continue; //new
                        if($rec[$field]) {
                            if(@$t[$field] != $rec[$field]) {
                                // echo "\nError: Inconistent! values for [$field]\n"; print_r($t); print_r($rec);
                                $t[$field] = $rec[$field];
                                // print_r($t); exit("\nNow should be corrected.\n");
                                $this->taxon[$taxonID] = $t;
                            }
                        }
                    }
                }
            }
            elseif($what == 'duplicate_id_rows') { // (Dec 7, 2026) the rows of the duplicate IDs, for the report
                if(isset($this->dup_line_set[$i])) $this->dup_rows[$i] = $rec;
            }
            elseif($what == 'build_mof_and_occurrences_array') { self::build_mof_and_occurrences_array($rec); @$this->debug['counts']['count rec']++; }
            elseif($what == 'initialize_references_info') {
                /*Array( -- the master sources.tsv (references.tsv, column full_reference, before Nov 27, 2026)
                    [identifier] => https://doi.org/10.1093/jn/44.1.43
                    [citation] => A. A. Heidebrecht;R. MacVicar;O. B. Ross;C. K. Whitehair. 1951. Composition of swine milk. I. Major constituents and carotene, vitamin A and vitamin C. pp. 43-50. Journal of Nutrition. vol. 44
                )*/
                $this->references_info[$rec['identifier']] = $rec['citation'] ?? $rec['full_reference']; // full_reference: the old name of citation
            }
            elseif($what == 'generate_MVA') self::generate_MVA($rec);
            elseif($what == 'build_taxon_info') self::build_taxon_info($rec); //this is an external call; from: GenerateTB_Files_Functions.php
            elseif($what == 'build_occurrence_info') self::build_occurrence_info($rec); //this is an external call; from: GenerateTB_Files_Functions.php
            elseif($what == 'occurrence_filled_fields') { // (Dec 22, 2026) external call from GenerateTB_Files_Functions::occurrence_filled_fields(): $this->source_occ set by the caller
                if(($mID = trim((string) @$rec['measurementID'])) !== '' && isset($this->source_occ[$mID]))
                    foreach(self::occurrence_values_to_carry($rec, $this->source_occ[$mID]) as $field => $val) $this->occ_filled[$mID][$field] = '';
            }
        }
        if($what == 'build_taxon_info') return $this->taxon_info;
        if($what == 'build_occurrence_info') return $this->occurrence_info;
        if($what == 'occurrence_filled_fields') return $this->occ_filled;
    }
    private function start_duplicate_check($what, $field)
    {   // (Dec 7, 2026) process_table($file, $what) records the line numbers of each $field value (see report_duplicate_ids())
        $this->dup_check = array('what' => $what, 'field' => $field, 'first' => array(), 'dups' => array(), 'blank' => 0);
    }
    private function report_duplicate_ids($input_file, $field, $cols)
    {   // (Dec 7, 2026) an ID ($field: measurementID in traits.tsv, taxonID in taxon.tsv) on more than one row ->
        // [dataset]_duplicate_[field]s_[date].tsv in the dataset's neo4j_analyzed/ (TB_files/[dataset]_TraitBank/neo4j_analyzed/),
        // one row per input row of each such ID, with $cols (null: all the file's columns).
        // (Dec 10, 2026) written on every run. (Dec 14, 2026) all unique: no report, older ones deleted. (Dec 21, 2026) a plain table, no "# Run:"
        // and "# Result:" lines (they broke the table): the result is on screen (the run's log) and in the debug counts; the name has the date.
        require_library('connectors/AnalyzeMoF_API');
        $check = $this->dup_check; $this->dup_check = array();
        $dataset = basename(dirname(dirname($input_file))); // e.g. 23073330_Botany_Lite (TB_files/23073330_Botany_Lite/input_files/traits.tsv)
        $input_name = basename($input_file);                // e.g. traits.tsv, taxon.txt
        $folder = AnalyzeMoF_API::analyzed_folder($dataset); if(!is_dir($folder)) mkdir($folder, 0775, true);
        $file = "$folder/{$dataset}_duplicate_{$field}s_" . date('Y-m-d') . ".tsv";
        if(is_file($file)) unlink($file); // a same-day rerun: no stale report
        $dups = $check['dups'];
        $rows = 0; foreach($dups as $lines) $rows += count($lines) + 1;
        $msg = "$field in $input_name: " . number_format(count($check['first'])) . " distinct; on more than one row: " . number_format(count($dups)) . " (" . number_format($rows) . " rows); blank: " . number_format($check['blank']);
        echo "\n$msg\n"; $this->debug['counts']["$field check"] = $msg;
        if(!$dups) { Functions::prepend_report_header($file); return; } // (Dec 14, 2026) every ID unique: no report, older ones deleted
        $this->dup_line_set = array();
        foreach($dups as $id => $lines) { $this->dup_line_set[$check['first'][$id]] = (string) $id; foreach($lines as $l) $this->dup_line_set[$l] = (string) $id; }
        unset($check); // free memory before the second read
        $this->dup_rows = array();
        self::process_table($input_file, 'duplicate_id_rows');
        if($cols === null) { // every column the file has (from the rows read), but the ID itself
            $cols = array(); foreach($this->dup_rows as $rec) foreach(array_keys($rec) as $c) if($c !== $field) $cols[$c] = '';
            $cols = array_keys($cols);
        }
        // the IDs are compared without leading/trailing spaces: "kind" says whether the rows have the very same value, or differ only by spaces
        // (e.g. Botany Literature's taxon.txt: "Abatia parviflora" and "Abatia parviflora "); "as in the file" shows the value between [ ]
        $fh = fopen($file, 'w');
        fwrite($fh, implode("\t", array_merge(array($field, "rows with this $field", 'kind', "$field as in the file", "line in $input_name"), $cols)) . "\n");
        $clean = fn($x) => str_replace(array("\t", "\r", "\n"), ' ', (string) $x);
        $by_id = array(); foreach($this->dup_line_set as $line => $id) $by_id[$id][] = $line;
        $kinds = array();
        foreach($by_id as $id => $lines) {
            sort($lines);
            $raws = array(); foreach($lines as $line) $raws[] = (string) @$this->dup_rows[$line][$field];
            $kind = (count(array_unique($raws)) < count($raws)) ? 'same value' : 'differ only by spaces';
            @$kinds[$kind]++;
            foreach($lines as $line) {
                $rec = @$this->dup_rows[$line];
                $vals = array($id, count($lines), $kind, '[' . @$rec[$field] . ']', $line); foreach($cols as $c) $vals[] = @$rec[$c];
                fwrite($fh, implode("\t", array_map($clean, $vals)) . "\n");
            }
        }
        fclose($fh);
        $this->dup_line_set = array(); $this->dup_rows = array();
        $k = array(); foreach($kinds as $kind => $n) $k[] = number_format($n) . " $kind"; $k = implode(', ', $k);
        echo "Duplicate {$field}s ($k), every row: [$file]\n"; $this->debug['counts']["$field check"] .= " ($k)";
    }
    /* (Dec 22, 2026) The Data Managers' occurrences file (occurrence(s).tsv|.txt, e.g. Biochemistry's occurrences.txt), if the dataset has one.
       Occurrences.tsv in TB_files is still carried over from it as it is (generate_TB_files). Here its fields also go into the DwCA, so analyze_MoF
       checks them, e.g. Biochemistry's bodyPart GO_0005623 (not in the terms list) and PATO_0000033 (a measurement term):
       - link: a row goes with the trait row whose measurementID equals its occurrenceID (Biochemistry: 195 of 196 rows; Body Size: none of 4,835).
         An unlinked row is not written (it would be an orphan occurrence, which analyze_MoF rule 6 drops); the log lists it.
       - each field (not occurrenceID, taxonID; not blank), where the trait row has no value of its own (occurrence_values_to_carry()):
         1. the occurrence extension has it (bodyPart, SampleSize, sex, lifeStage, locality, ...): on that trait's occurrence
         2. else the MoF extension has it (measurementUnit, measurementRemarks, Concentration): on the trait's MoF row
         3. else it is not carried; the log names it
       generate_TB_files leaves these values out of Traits.tsv (GenerateTB_Files_Functions::occurrence_filled_fields()), so Traits.tsv stays as
       the Data Managers gave it. */
    private function load_source_occurrences($concept_id)
    {
        $this->source_occ = array(); $this->source_occ_file = '';
        $this->source_occ_stats = array('linked' => array(), 'carried' => array(), 'clash' => array(), 'not carried' => array());
        ob_start(); $file = $this->get_generic_file_path($concept_id, 'occurrence'); ob_end_clean(); // most datasets have none: no "not found" line in the log
        if(!$file) return;
        $this->source_occ_file = $file;
        $this->occurrence_info = array();
        $this->source_occ = (array) self::process_table($file, 'build_occurrence_info'); // by occurrenceID
        // the fields each extension accepts, e.g. bodyPart: occurrence; measurementUnit, measurementRemarks (and Concentration): MoF
        $o = new \eol_schema\Occurrence_specific(); $m = new \eol_schema\MeasurementOrFact_specific();
        $this->ext_fields = array('occurrence' => (array) $o->accepted_properties_by_name, 'mof' => (array) $m->accepted_properties_by_name);
    }
    function occurrence_values_to_carry($trait_rec, $occ_rec, &$clashes = null)
    {   /* (Dec 22, 2026) The values a Data Managers' occurrence row fills on its trait row: each non-blank field (not occurrenceID, taxonID) the
           trait row has no value of its own for. A value the trait row has is kept; if it differs, the field is listed in $clashes.
           The one rule for the convert (it carries these values) and generate_TB_files (it leaves them out of Traits.tsv). */
        $carry = array(); $clashes = array();
        foreach((array) $occ_rec as $field => $val) {
            if($field === 'occurrenceID' || $field === 'taxonID' || trim((string) $val) === '') continue;
            $own = trim((string) @$trait_rec[$field]);
            if($own === '') $carry[$field] = $val;
            elseif($own !== trim((string) $val)) $clashes[] = $field;
        }
        return $carry;
    }
    private function source_occurrences_summary()
    {   // (Dec 22, 2026) the log block for load_source_occurrences()
        if(!$this->source_occ_file) { echo "\nOccurrences file: none\n"; return; }
        $s = $this->source_occ_stats;
        $ids = array_map('strval', array_keys($this->source_occ));
        $unlinked = array_values(array_filter($ids, fn($id) => trim($id) !== '' && !isset($s['linked'][$id])));
        $fmt = function($counts) { $out = array(); foreach($counts as $f => $n) $out[] = "$f " . number_format($n); return $out ? implode(', ', $out) : 'none'; };
        echo "\nOccurrences file [" . basename($this->source_occ_file) . "]: " . number_format(count($ids)) . " occurrenceIDs; linked to a trait (occurrenceID = measurementID): "
            . number_format(count($s['linked'])) . "; not linked (not written): " . number_format(count($unlinked))
            . ($unlinked ? (count($unlinked) > 20 ? ", e.g. " : ": ") . implode(', ', array_slice($unlinked, 0, 20)) : '') . "\n";
        foreach(array('occurrence_specific.tab', 'measurement_or_fact_specific.tab') as $tab) echo "  carried to $tab: " . $fmt($s['carried'][$tab] ?? array()) . "\n";
        if($s['not carried']) echo "  not carried (in neither the occurrence nor the MoF extension; or a MoF field on an association row): " . $fmt($s['not carried']) . "\n";
        echo "  the trait's own value kept (it differs from its occurrence's): " . $fmt($s['clash']) . "\n";
    }
    private function build_mof_and_occurrences_array($rec) //this is Traits
    {   /*Array(
            [measurementID] => toxins1
            [taxonID] => Remipedia
            [scientificName] => Remipedia
            [taxonKey] => 
            [infer] => TRUE
            [exclude] => 
            [measurementType] => https://www.wikidata.org/entity/Q3386847
            [measurementValue] => http://purl.obolibrary.org/obo/OMIT_0027854
            [measurementUnit] => 
            [measurementRemarks] => 
            [source] => https://doi.org/10.1093/molbev/mst199
            [referenceID] => 
            and probably more...
        )*/
        // (Dec 22, 2026) the Data Managers' occurrence row of this trait (its occurrenceID = this measurementID), if any: the values it fills
        // (where this trait row has none) go on this row's occurrence or MoF row. See load_source_occurrences().
        $to_occ = array(); $to_mof = array();
        if($this->source_occ && ($mID = trim((string) @$rec['measurementID'])) !== '' && isset($this->source_occ[$mID])) {
            $this->source_occ_stats['linked'][$mID] = '';
            foreach(self::occurrence_values_to_carry($rec, $this->source_occ[$mID], $clashes) as $field => $val) {
                if(isset($this->ext_fields['occurrence'][$field]))  $to_occ[$field] = $val;
                elseif(isset($this->ext_fields['mof'][$field]))     $to_mof[$field] = $val;
                else @$this->source_occ_stats['not carried'][$field]++;
            }
            foreach($clashes as $field) @$this->source_occ_stats['clash'][$field]++;
        }

        $occurrence_id = md5(json_encode($rec));
        $rec['occurrenceID'] = $occurrence_id;

        // /* This is the version where we ignore the TB occurrences file and just generate our own using the available Traits
        //step 1: write occurrence
        $o = new \eol_schema\Occurrence_specific();
        $o->occurrenceID = $occurrence_id;
        $o->taxonID = $rec['taxonID'];
        if(trim((string) @$rec['targetTaxonID']) !== '') { // (Dec 5, 2026) an association row: the source's sex/lifeStage belong to its occurrence (no MoF row to carry them)
            foreach(array('sex', 'lifeStage') as $c) if((string) @$rec[$c] !== '') { $o->$c = $rec[$c]; unset($rec[$c]); }
        }
        foreach($to_occ as $field => $val) { $o->$field = $val; @$this->source_occ_stats['carried']['occurrence_specific.tab'][$field]++; } // (Dec 22, 2026)
        /* No need to add these two since they are now accepted in MoF below
        if($val = @$rec['sex']) $o->sex = $val;
        if($val = @$rec['lifeStage']) $o->lifeStage = $val;
        */
        if(!isset($this->occurrence_ids[$occurrence_id])) {
            $this->archive_builder->write_object_to_file($o);
            $this->occurrence_ids[$occurrence_id] = '';
        }
        // */

        // /* check /source if in master sources.tsv -- per Jen: https://github.com/EOL/ContentImport/issues/52#issuecomment-6662636355
        if($source = @$rec['source']) {
            if($full_ref = @$this->references_info[$source]) {}
            else $this->debug['referenceIDs']['undefined referenceID'][$source] = '';
        }
        // (Nov 27, 2026) a contributor is a Source too (Data Managers' plan): each contributor ID ("id1|id2") must be in the master sources.tsv
        if($contributor = @$rec['contributor']) {
            foreach(array_map('trim', explode("|", $contributor)) as $id) {
                if($id !== '' && !isset($this->references_info[$id])) $this->debug['referenceIDs']['undefined referenceID'][$id] = '';
            }
        }
        // */

        /* NO LONGER NEEDED
        $meta = array('taxonKey' => @$rec['taxonKey'], 'infer' => @$rec['infer'], 'exclude' => @$rec['exclude']);
        $meta = json_encode($meta);
        if(@$rec['measurementRemarks']) $rec['measurementRemarks'] .= " || $meta";
        else                            $rec['measurementRemarks'] = $meta;
        */

        // (Dec 5, 2026) an association row (specs A-E, ~/Desktop/standup/Dec3_associations_in_Traits_plan.md): targetTaxonID filled ->
        // an association from this row's occurrence to a target occurrence of targetTaxonID; no MoF row. The target taxon is its own Taxon.tsv row (spec B).
        if(($target = trim((string) @$rec['targetTaxonID'])) !== '') {
            foreach($to_mof as $field => $val) @$this->source_occ_stats['not carried'][$field]++; // (Dec 22, 2026) an association row has no MoF row
            self::write_association($rec, $target);
            if(@$rec['referenceID']) self::write_references($rec);
            return;
        }
        foreach(array('targetTaxonID', 'targetScientificName', 'targetTaxonKey') as $c) unset($rec[$c]); // blank on a regular trait row

        //step 2: write mof
        unset($rec['taxonID']);
        unset($rec['scientificName']);
        unset($rec['taxonKey']);

        // these 5 are now part of MoF schema or the add_property() in vendor/DarwinCoreExtensionBase.php
        // unset($rec['infer']);
        // unset($rec['exclude']);
        // unset($rec['verbatimScientificName']); //from 22923616_Fung_ecol_trai_reco_and_taxo_meta (http://rs.gbif.org/terms/1.0/verbatimScientificName) - now officially included in MoF
        // unset($rec['sex']);
        // unset($rec['lifeStage']);

        foreach($to_mof as $field => $val) { $rec[$field] = $val; @$this->source_occ_stats['carried']['measurement_or_fact_specific.tab'][$field]++; } // (Dec 22, 2026)

        // print_r($rec); //exit("\nstop x 1\n");
        $mof = new \eol_schema\MeasurementOrFact_specific();
        // (Nov 30, 2026) in the new TraitBank model every Traits.tsv row is a trait: traits.tsv has no measurementOfTaxon column (none of the 22 datasets),
        // but a DwCA needs it on trait rows, e.g. for analyze_MoF's trait-row check. A value the row already has is kept (set by the loop below).
        if(!isset($rec['measurementOfTaxon'])) $mof->measurementOfTaxon = 'true';
        $fields = array_keys($rec); //print_r($fields); exit;
        foreach($fields as $field) $mof->$field = $rec[$field];
        if(!isset($mof->measurementID)) $mof->measurementID = Functions::generate_measurementID($mof, $this->resource_id);
        $this->archive_builder->write_object_to_file($mof); @$this->debug['counts']['count mof writes']++;

        //step 3: write Reference
        if(@$rec['referenceID']) {
            self::write_references($rec);
        }
    }
    private function write_association($rec, $target)
    {   // (Dec 5, 2026) Traits.tsv association row -> a target occurrence + an Association (associationID = measurementID, associationType = measurementType)
        if(!isset($this->taxon[$target])) @$this->debug['counts']['association: targetTaxonID not in Taxon.tsv']++;
        $target_oID = md5('target|' . @$rec['measurementID'] . '|' . $target);
        if(!isset($this->occurrence_ids[$target_oID])) {
            $o = new \eol_schema\Occurrence_specific();
            $o->occurrenceID = $target_oID;
            $o->taxonID = $target;
            $this->archive_builder->write_object_to_file($o);
            $this->occurrence_ids[$target_oID] = '';
        }
        $a = new \eol_schema\Association();
        $a->associationID = @$rec['measurementID'] ?: md5('association|' . json_encode($rec));
        $a->occurrenceID = $rec['occurrenceID'];
        $a->associationType = $rec['measurementType'];
        $a->targetOccurrenceID = $target_oID;
        $skip = array('measurementID', 'occurrenceID', 'measurementType', 'measurementValue', 'taxonID', 'scientificName', 'taxonKey', 'targetTaxonID', 'targetScientificName', 'targetTaxonKey');
        foreach($rec as $field => $val) { // the other columns the association extension has (source, referenceID, measurementRemarks, ...)
            if(in_array($field, $skip) || (string) $val === '') continue;
            if(isset($a->accepted_properties_by_name[$field])) $a->$field = $val;
            else @$this->debug['counts']["association: column not in the association extension, left out: $field"]++;
        }
        $this->archive_builder->write_object_to_file($a); @$this->debug['counts']['count association writes']++;
    }
    private function write_references($rec)
    {   /*Array(
            [measurementID] => Milkdata_284
            [measurementType] => http://eol.org/schema/terms/AminoAcidCompositionOfMilk
            [measurementValue] => http://purl.obolibrary.org/obo/CHEBI_26271
            [measurementUnit] => 
            [measurementRemarks] => Values converted by Dr. van Tienhoven from units of micromol/g or from number of residues.  Data reported as number of amino acid residues per molecule of protein were converted to concentrations by multiplying the molecular weight (mw) of each amino acid by the number of residues (n) and then determining the sum of the product nmw, and finally converting these to a percentage for each amino acid.  The particular protein that was analyzed for its amino acid content: lysozyme.
            [source] => https://doi.org/10.1007/BF00230951
            [referenceID] => https://doi.org/10.1016/S0021-9258(19)43726-5
            [occurrenceID] => 01d2c6f4538a959130b2fdd9b1785a3a
        )*/
        $referenceIDs = explode("|", $rec['referenceID']);
        $referenceIDs = array_map('trim', $referenceIDs);
        foreach($referenceIDs as $referenceID) {
            if($full_ref = @$this->references_info[$referenceID]) {
                $r = new \eol_schema\Reference();
                $r->full_reference = $full_ref;
                $r->identifier = $referenceID;
                if(!isset($this->reference_ids[$r->identifier])){
                    $this->reference_ids[$r->identifier] = '';
                    $this->archive_builder->write_object_to_file($r);
                }
            }
            else $this->debug['referenceIDs']['undefined referenceID'][$referenceID] = '';
        }
    }
    private function write_taxon_ext()
    {
        foreach($this->taxon as $key => $rek) {
            $rek = self::pipe_taxonKey_is_man($rek); // (Dec 19, 2026) several IDs in taxonKey -> taxonMap 'man'
            $t = new \eol_schema\Taxon();
            $fields = array_keys($rek);
            foreach($fields as $field) {
                if($field == 'taxonKey') {
                    if($val = $rek[$field]) {
                        if(is_numeric($val)) $t->EOLid = $val;
                    }
                }
                else {
                    if($field == 'taxonRemarks') {
                        if(@$rek['taxonRemarks']) $t->$field = "<{".$rek[$field]."}>";
                        else                      $t->$field = $rek[$field]; 
                    }
                    else                         $t->$field = $rek[$field];
                }
            }
            // $t->EOLid = '';
            // if($val = @$rek['taxonKey']) {
            //     if(is_numeric($val)) $t->EOLid = $val;
            // }

            // $t->scientificName = '';
            // $t->kingdom = '';
            $this->archive_builder->write_object_to_file($t);
        }
    }
    private function pipe_taxonKey_is_man($rek)
    {   /* (Dec 19, 2026) a taxonKey with several IDs (pipe-separated, e.g. '47127905|5604672|38798') was set by hand by the Data Managers, so its
           taxonMap is 'man' even when they forgot to write it (the user, Dec 19, 2026). Then it is never matched (DwCA_MatchTaxa2DH) and
           generate_TB_files writes it as given (from old_taxonKey). The key is taxon.tsv's (old_taxonKey), or traits.tsv's when that one replaced
           it (compile_taxon_info_from_traits_file); then old_taxonKey becomes that key, so it is the one written. Counted, and listed in the run log. */
        $key = trim((string) @$rek['taxonKey']); $old = trim((string) @$rek['old_taxonKey']);
        if(strpos($key, '|') === false && strpos($old, '|') === false) return $rek;
        if((string) @$rek['taxonMap'] === 'man') { @$this->debug['counts']['taxonKey with several IDs: taxonMap already man']++; return $rek; }
        $was = (string) @$rek['taxonMap'];
        $rek['taxonMap'] = 'man';
        if(strpos($old, '|') === false) $rek['old_taxonKey'] = $key; // only traits.tsv's key has several IDs: that is the one kept
        $n = @++$this->debug['counts']['taxonKey with several IDs: taxonMap set to man (it was blank or another value)'];
        if($n <= 20) echo "\ntaxonMap set to 'man' (taxonKey with several IDs): taxonID [" . @$rek['taxonID'] . "] taxonKey [" . $rek['old_taxonKey'] . "] taxonMap was [" . $was . "]";
        return $rek;
    }
    private function initialize_references_info()
    {
        $concept_id = $this->main_datasets['References_conceptID'];
        if (!($local = $this->get_generic_file_path($concept_id, 'sources'))) exit("\nERROR: No sources.tsv (the master References file)\n");
        else {
            $this->master_sources_file = $local; // (Dec 9, 2026) for the report's header (write_undefined_refs_header())
            self::process_table($local, 'initialize_references_info');
        }
    }
    function generate_measurements_values_associations() //external function
    {
        if (!($local = $this->get_generic_file_path($this->main_datasets['Terms_conceptID'], 'terms'))) exit("\nERROR: No terms.tsv\n");
        else {
            self::process_table($local, 'generate_MVA');
            return array('values' => $this->eol_term_values, 'measurements' => $this->eol_term_measurements, 'associations' => $this->eol_term_associations,
                         'metadata' => @$this->eol_term_metadata ?: array(), //metadata: used by AnalyzeMoF_API.php for context and child MoF rows
                         'names' => @$this->eol_term_names ?: array()); //(Dec 14, 2026) uri => name, every type: for AnalyzeMoF_API.php's rule 7 warnings
        }
    }
    private function generate_MVA($rec)
    {   /*Array(
            [attribution] => BROT trait database. Traits: units and categories (Propagule), http://www.uv.es/jgpausas/brot.htm;
            [definition] => The dispersal unit for sexual regeneration.
            [name] => propagule
            [type] => measurement
            [uri] => http://eol.org/schema/terms/Propagule
            [parent uris] => 
            [synonym of uri] => 
            [units term] => 
            [symmetrical assoc] => 
            [inverse of] => 
            [incompatible with clade] => 
            [exclusive to clade] => 
        )*/
        if(substr($rec['uri'], 0, 4) == 'http') $this->eol_term_names[trim($rec['uri'])] = trim((string) @$rec['name']); //(Dec 14, 2026) every type
        if($rec['type'] == 'value') {
            if(substr($rec['uri'], 0, 4) == 'http') $this->eol_term_values[trim($rec['uri'])] = '';       //list of URI values
        }
        elseif($rec['type'] == 'measurement') {
            if(substr($rec['uri'], 0, 4) == 'http') $this->eol_term_measurements[trim($rec['uri'])] = ''; //list of URI measurements
        }
        elseif($rec['type'] == 'association') {
            if(substr($rec['uri'], 0, 4) == 'http') $this->eol_term_associations[trim($rec['uri'])] = ''; //list of URI associations
        }
        elseif($rec['type'] == 'metadata') {
            if(substr($rec['uri'], 0, 4) == 'http') $this->eol_term_metadata[trim($rec['uri'])] = '';     //list of URI metadata (e.g. sample size, locality, contributor)
        }
    }
    private function build_taxon_info($rec) //called externally
    {   /*Array( sample $rec from: 22923616_Fung_ecol_trai_reco_and_taxo_meta
            [taxonID] => Fungi
            [scientificName] => Fungi
            [canonicalName] => Fungi
            [taxonKey] => 46702383
            [taxonRank] => kingdom
            [higherClassification] => Eukaryota
            [taxonRemarks] => 
        )*/
        $this->taxon_info[$rec['taxonID']] = $rec;
    }
    private function build_occurrence_info($rec) //called externally
    {   /*Array(
            [occurrenceID] => geng_1
            [taxonID] => Platanus orientalis
            [bodyPart] => http://purl.obolibrary.org/obo/PO_0025034
            [Concentration] => 0.42
            [measurementUnit] => https://eol.org/schema/terms/picomolpermetersquaredpersecond
            [measurementRemarks] => production measured per single leaf area
            [SampleSize] => 
        )*/
        $this->occurrence_info[$rec['occurrenceID']] = $rec;
    }  
}
?>