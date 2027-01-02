<?php
namespace php_active_record;
/* */
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class GenerateTB_Files_Functions extends ZenodoTraitBankAPI
{
    public $compatibleAncestors_file = "https://github.com/eliagbayani/EOL-connector-data-files/raw/refs/heads/master/neo4j_tasks/AncestryIndex_compatibleAncestors.tsv";

    private $input_headers_cache = array(); // see input_headers()

    function __construct() {}
    private function input_headers($basename)
    {   /* (Jan 2, 2027) the column names of the Data Managers' file [basename] ('taxon' or 'traits'; get_headers()), read once per run and kept.
           They were read again for every taxon and every trait row, each time with a search of the input_files/ folder: for TRY plant traits
           97,695 + 514,739 reads, and "Using [trait.tsv] for [traits]" printed 514,739 times, once per trait row (Jenkins build 34, Jan 2, 2027;
           get_generic_file_path() prints it when the file's name is another form of the one asked for). The file doesn't change during the run. */
        if(!array_key_exists($basename, $this->input_headers_cache)) $this->input_headers_cache[$basename] = self::get_headers($this->concept_id, $basename);
        return $this->input_headers_cache[$basename];
    }
    function write_Taxon_input_file($taxon_info)
    {   //print_r($taxon_info); exit("\nelix 1\n");
        /*Array(
            [taxonID] => 1133516
            [scientificName] => Acanthophoenix crinita
            [higherClassification] => Arecales|Acanthophoenix|
            [order] => Arecales
            [family] => 
            [genus] => Acanthophoenix
            [taxonRank] => species
            [taxonRemarks] => Trait: [ IndexGroup:[Angiosperms] - IndexHC:[.*?\|Arecales\|.*?] ] || source_taxonID: [Acanthophoenix crinita]
            [canonicalName] => Acanthophoenix crinita
            [EOLid] => 1133516
            [taxonMap] => auto
            [superfamily] => 
            [source_taxonID] => Acanthophoenix crinita
        )*/
        $headers = $this->input_headers('taxon'); // (Jan 2, 2027) read once per run, not once per taxon
        // /* New
        if(!in_array('taxonKey', $headers)) $headers = $this->insert_array($headers, 'taxonKey', 'scientificName');
        // */
        if(!in_array('taxonMap', $headers)) $headers[] = 'taxonMap';
        $headers = $this->insert_array($headers, 'taxonMap', 'taxonKey');

        if($this->with_old_taxonKey_valuesYN) $headers = $this->insert_array($headers, 'old_taxonKey', 'taxonKey');

        /*Array( $headers
            [0] => taxonID
            [1] => scientificName
            [2] => taxonKey
            [3] => taxonRank
            [4] => genus
            [5] => family
            [6] => superfamily
            [7] => order
        )*/
        $save = array();
        // /* version 2
        foreach($headers as $field) {
            if($field == 'taxonID')         $save['taxonID']      = $taxon_info['source_taxonID'];
            if($field == 'old_taxonKey')    $save['old_taxonKey'] = $taxon_info['old_taxonKey'];
            else {
                if($field) $save[$field] = $taxon_info[$field]; 
            }
        }
        // */
        /* version 1
        $save['taxonID'] = $taxon_info['source_taxonID'];
        $save['taxonKey'] = $taxon_info['taxonKey'];
        $save['taxonMap'] = $taxon_info['taxonMap'];
        $save['infer'] = @$taxon_info['infer'];
        $save['exclude'] = @$taxon_info['exclude'];
        $save['canonicalName'] = $taxon_info['canonicalName'];
        $save['scientificName'] = $taxon_info['scientificName'];
        $save['parentNameUsageID'] = @$taxon_info['parentNameUsageID'];
        $save['higherClassification'] = $taxon_info['higherClassification'];
        $save['kingdom'] = @$taxon_info['kingdom'];
        $save['phylum'] = @$taxon_info['phylum'];
        $save['class'] = @$taxon_info['class'];
        $save['order'] = @$taxon_info['order'];
        $save['family'] = @$taxon_info['family'];
        $save['genus'] = @$taxon_info['genus'];
        $save['species'] = @$taxon_info['species'];
        $save['taxonRemarks'] = ''; //@$taxon_info['taxonRemarks']; works but per Katja should be blank
        $save['source'] = @$taxon_info['source'];
        */
        if(isset($save['old_taxonKey'])) unset($save['old_taxonKey']); //one place to exclude old_taxonKey from taxon.tsv
        self::write_to_text($save, 'Taxon');
    }
    function taxonKey_results($raw_taxa, $taxon_file)
    {   /* (Dec 22, 2026) what our script did with each taxon's taxonKey: our taxon.tsv ($taxon_file) vs the Data Managers' taxon.tsv
           ($raw_taxa: get_orig_input_file($concept_id, 'taxon'), keyed by taxonID), taxon by taxonID. taxonMap in our taxon.tsv (buildup_taxon()):
             'man'  = their key, never overwritten (given as 'man', or several IDs)
             blank  = our script assigned no key: theirs is kept (or blank, if they gave none)
             'auto' = our script assigned the key: the same as theirs, theirs was blank, or replaced by ours
           Returns the counts, or false (no taxon.tsv). */
        $n = array('man' => 0, 'man changed' => 0, 'none kept' => 0, 'none blank' => 0, 'none changed' => 0,
                   'same' => 0, 'they gave none' => 0, 'replaced' => 0, 'other' => array(), 'total' => 0, 'not in raw' => 0, 'raw' => count((array) $raw_taxa));
        $norm = function($k) { // several IDs: written as buildup_taxon() writes them, e.g. '2719049|2719054|' -> '2719049|2719054'
            $k = trim((string) $k);
            return strpos($k, '|') === false ? $k : implode('|', array_values(array_filter(array_map('trim', explode('|', $k)), 'strlen')));
        };
        if(!($fh = @fopen($taxon_file, 'r'))) return false;
        $h = explode("\t", rtrim((string) fgets($fh), "\r\n"));
        while(($line = fgets($fh)) !== false) {
            if(trim($line) === '') continue;
            $r = array_combine($h, array_slice(array_pad(explode("\t", rtrim($line, "\r\n")), count($h), ''), 0, count($h)));
            $n['total']++;
            $id = (string) $r['taxonID'];
            if(!isset($raw_taxa[$id])) { $n['not in raw']++; continue; }
            $theirs = $norm(@$raw_taxa[$id]['taxonKey']); $ours = trim((string) @$r['taxonKey']); $map = trim((string) @$r['taxonMap']);
            if($map === 'man')      $n[$ours === $theirs ? 'man' : 'man changed']++;
            elseif($map === '')     $n[$ours !== $theirs ? 'none changed' : ($theirs === '' ? 'none blank' : 'none kept')]++;
            elseif($map === 'auto') $n[$ours === $theirs ? 'same' : ($theirs === '' ? 'they gave none' : 'replaced')]++;
            else $n['other'][$map] = (@$n['other'][$map] ?: 0) + 1;
        }
        fclose($fh);
        return $n;
    }
    function taxonKey_results_text($n)
    {   // (Dec 22, 2026) the counts of taxonKey_results() as a table; the rows "No key assigned", "same" and "different" always, the others when they have taxa
        $f = function($x) { return number_format($x); };
        $are = function($x) { return $x == 1 ? 'is' : 'are'; };
        $all = function($x) { return $x == 1 ? '' : 'all '; }; // "all 371 are ...", but "1 is ..."
        $rows = array();
        if($n['man'] || $n['man changed'])
            $rows[] = array("The Data Managers' key", 'man', $f($n['man'] + $n['man changed']),
                            $n['man changed'] ? $f($n['man']) . " " . $are($n['man']) . " theirs, as given; " . $f($n['man changed']) . " CHANGED" : $all($n['man']) . $f($n['man']) . " " . $are($n['man']) . " theirs, as given");
        $parts = array();
        if($n['none kept'])    $parts[] = $f($n['none kept'])  . " " . $are($n['none kept']) . " the Data Managers' key, unchanged";
        if($n['none blank'])   $parts[] = $f($n['none blank']) . " " . $are($n['none blank']) . " blank (they gave none)";
        if($n['none changed']) $parts[] = $f($n['none changed']) . " CHANGED (not the Data Managers' key)";
        $none = $n['none kept'] + $n['none blank'] + $n['none changed'];
        $rows[] = array('No key assigned', 'blank', $f($none), !$parts ? '-' : (count($parts) == 1 && !$n['none changed'] ? $all($none) . $parts[0] : implode('; ', $parts)));
        $rows[] = array('Key assigned, same as theirs', 'auto', $f($n['same']), 'same as theirs');
        if($n['they gave none']) $rows[] = array('Key assigned, they gave none', 'auto', $f($n['they gave none']), 'ours');
        $rows[] = array('Key assigned, different from theirs', 'auto', $f($n['replaced']), 'replaced by ours');
        foreach($n['other'] as $map => $c) $rows[] = array('Other taxonMap value', $map, $f($c), 'not a value our script writes');
        $out = self::box_table(array("Our script's result", 'taxonMap', 'Taxa', 'taxonKey in taxon.tsv'), $rows);
        $out .= "Total: " . $f($n['total']) . " taxa in our taxon.tsv; the Data Managers' taxon file: " . $f($n['raw'])
              . ($n['not in raw'] ? "; " . $f($n['not in raw']) . " of ours not in theirs (by taxonID)" : '') . "\n";
        return $out;
    }
    function box_table($headers, $rows)
    {   // (Dec 22, 2026) a text table with box-drawing lines (UTF-8): the headers centered, the cells left-aligned, a line between rows
        $w = array();
        foreach(array_merge(array($headers), $rows) as $r) foreach(array_values($r) as $i => $c) $w[$i] = max(@$w[$i] ?: 0, mb_strlen((string) $c));
        $line = function($l, $m, $r) use ($w) { return $l . implode($m, array_map(function($x) { return str_repeat('─', $x + 2); }, $w)) . $r . "\n"; };
        $cells = function($r, $center) use ($w) {
            $o = '│';
            foreach($w as $i => $x) { $c = (string) @$r[$i]; $pad = $x - mb_strlen($c); $left = $center ? intdiv($pad, 2) : 0;
                                      $o .= ' ' . str_repeat(' ', $left) . $c . str_repeat(' ', $pad - $left) . ' │'; }
            return $o . "\n";
        };
        $out = $line('┌', '┬', '┐') . $cells(array_values($headers), true);
        foreach($rows as $r) $out .= $line('├', '┼', '┤') . $cells(array_values($r), false);
        return $out . $line('└', '┴', '┘');
    }
    function write_taxonKey_results()
    {   /* (Dec 22, 2026) the taxonKeys table (taxonKey_results_text()) of this run, printed and added at the end of the dataset's newest
           name matching stats file, written by match_taxa_2DH (DwCA_MatchTaxa2DH_Functions::write_name_matching_stats()), e.g.
           TB_files/22943466_Sexual_Syst_and_Char_TraitBank/neo4j_analyzed/22943466_Sexual_Syst_and_Char_name_matching_stats_2026-12-22.txt.
           A table already there (an earlier run of this step) is replaced, never added twice. No such file (match_taxa_2DH last ran before
           Dec 22, 2026): one is made, dated today, with only this table. The Data Managers' datasets only (a concept_id).
           Their taxon file: see taxonKey_results_source() (after we publish, our raw copy is our own version: theirs is then downloaded).
           Returns the file, or false (a WARNING only: the run goes on). */
        if(!$this->concept_id) return false;
        $base = preg_replace('/_TraitBank$/', '', (string) $this->resource_id); // e.g. 22943466_Sexual_Syst_and_Char_TraitBank -> 22943466_Sexual_Syst_and_Char
        $taxon_file = $this->TB_folder . "/$this->resource_id/input_files/" . (self::find_data_file($this->TB_folder . "/$this->resource_id/input_files", 'taxon') ?? 'taxon.tsv'); // (Dec 24, 2026) taxon.tsv (was Taxon.tsv)
        if(!is_file($taxon_file)) { echo "\nWARNING: no taxonKeys table: our taxon.tsv is missing\n"; return false; }
        if(!($src = self::taxonKey_results_source())) return false;
        [$raw_taxa, $label, $note] = $src;
        if(!$raw_taxa || !($n = self::taxonKey_results($raw_taxa, $taxon_file))) { echo "\nWARNING: no taxonKeys table: the Data Managers' taxon file ($label) has no rows\n"; return false; }
        $section = "----------taxonKeys in taxon.tsv----------[" . date('D Y-m-d h:i:s A') . "]\n"
                 . "generate_TB_files: our taxon.tsv vs the Data Managers' taxon file of $label, taxon by taxonID" . ($note !== '' ? " ($note)" : '') . "\n"
                 . self::taxonKey_results_text($n) . "----------taxonKeys end----------\n";
        echo "\n" . $section;
        require_library('connectors/AnalyzeMoF_API');
        $dir = AnalyzeMoF_API::analyzed_folder($base);
        $prefix = "{$base}_name_matching_stats_";
        $files = array();
        if(is_dir($dir)) foreach(scandir($dir) ?: array() as $f) if(strpos($f, $prefix) === 0 && preg_match('/_\d{4}-\d{2}-\d{2}\.txt$/', $f)) $files[] = $f;
        sort($files); // the date in the name: the newest is last
        if($files) {
            $file = "$dir/" . end($files);
            $text = preg_replace('/\n*----------taxonKeys in [Tt]axon\.tsv----------.*?----------taxonKeys end----------\n?/s', '', (string) file_get_contents($file)); // (Dec 24, 2026) [Tt]: tables written before the new names too
            $text = rtrim($text, "\n") . "\n\n" . $section;
        }
        else {
            if(!is_dir($dir) && !@mkdir($dir, 0775, true)) { echo "WARNING: cannot add the taxonKeys table: cannot make the folder [$dir]\n"; return false; }
            $file = "$dir/{$prefix}" . date('Y-m-d') . ".txt";
            $text = Functions::report_header(array("Dataset: $base", "(No name matching stats of match_taxa_2DH here: only the taxonKeys table)")) . "\n" . $section;
        }
        if(@file_put_contents($file, $text) === false) { echo "WARNING: cannot write the taxonKeys table to [$file]\n"; return false; }
        echo "taxonKeys table: in the name matching stats [$file]\n";
        return $file;
    }
    private function taxonKey_results_source()
    {   /* (Dec 22, 2026) the Data Managers' taxon rows to compare our taxon.tsv with (write_taxonKey_results()):
           array(rows keyed by taxonID, 'record N', a note or ''), or false (a WARNING is printed).
           Our raw copy (input_files/, its record in TB_files/<concept_id>.record_id) is the Data Managers' version, except after we publish:
           then it is our own version (ZenodoTraitBankAPI::version_is_ours()), our taxon.tsv itself, and compared with it every key would be
           "the same as theirs". Theirs is then the record our version was converted from ("converted from record: N" in its description):
           that record's taxon file (.tsv, else .txt; plain, else .gz or .zip) is downloaded to temp/, its MD5 checked, read, and deleted. */
        $f = $this->TB_folder . "/$this->concept_id.record_id";
        $raw_record = is_file($f) ? trim((string) file_get_contents($f)) : '';
        if($raw_record === '') return array($this->orig_taxon_input_file, "our raw copy (no record ID)", '');
        if(!($rec = self::zenodo_record_by_id($raw_record))) { echo "\nWARNING: no taxonKeys table: cannot read record $raw_record from Zenodo (is it ours or the Data Managers'?)\n"; return false; }
        if(!self::version_is_ours((string) @$rec['metadata']['description'], $raw_record)) return array($this->orig_taxon_input_file, "record $raw_record", '');
        $desc = html_entity_decode(strip_tags((string) $rec['metadata']['description']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if(!preg_match('/converted from record:\s*(\d+)/', $desc, $m)) {
            echo "\nWARNING: no taxonKeys table: our raw copy is our own version (record $raw_record), and its description doesn't say which record it was converted from\n"; return false;
        }
        $source = $m[1];
        if(!($src = self::zenodo_record_by_id($source))) { echo "\nWARNING: no taxonKeys table: cannot read record $source (the Data Managers' version) from Zenodo\n"; return false; }
        // taxon.tsv or taxon.txt, plain, else zipped or gzipped (e.g. Botany Literature's taxon.txt.zip): the first in this order
        $order = array('tsv', 'txt', 'tsv.gz', 'tsv.zip', 'txt.gz', 'txt.zip'); $file = null; $rank = 99;
        foreach((array) @$src['files'] as $x) {
            if(!preg_match('/^taxon\.(tsv|txt)(\.(?:gz|zip))?$/i', (string) @$x['key'], $mm)) continue;
            $r = array_search(strtolower($mm[1] . (isset($mm[2]) ? $mm[2] : '')), $order);
            if($r !== false && $r < $rank) { $file = $x; $rank = $r; }
        }
        if(!$file || empty($file['links']['self'])) { echo "\nWARNING: no taxonKeys table: record $source (the Data Managers' version) has no taxon.tsv or taxon.txt (plain, .gz or .zip)\n"; return false; }
        $dir = $this->TB_folder . "/$this->resource_id/temp";
        if(!is_dir($dir)) @mkdir($dir, 0775, true);
        $key = (string) $file['key']; $plain = preg_replace('/\.(gz|zip)$/i', '', $key); // e.g. taxon.txt.zip -> taxon.txt
        $dl = "$dir/dm_{$source}_" . $key; $dest = "$dir/dm_{$source}_" . $plain;
        $md5 = preg_replace('/^md5:/', '', strtolower((string) @$file['checksum']));
        if(!$this->download_url_to_file($file['links']['self'], $dl) || ($md5 !== '' && md5_file($dl) !== $md5)
           || ($dl !== $dest && !self::decompress_file($dl, $plain, $dest, $key))) {
            @unlink($dl); @unlink($dest); echo "\nWARNING: no taxonKeys table: cannot download [$key] of record $source (the Data Managers' version)\n"; return false;
        }
        if($dl !== $dest) @unlink($dl);
        require_library('connectors/ConvertNewModel_2DwCA');
        $func = new ConvertNewModel_2DwCA(false, array());
        ob_start(); $rows = $func->process_table($dest, 'build_taxon_info'); ob_end_clean();
        @unlink($dest);
        return array((array) $rows, "record $source", "our raw copy is our own version, record $raw_record, converted from it");
    }
    // (Dec 23, 2026) zenodo_record_by_id() moved to ZenodoTraitBankAPI (protected), so save_orig_input_files() uses it too
    function write_Occurrence_input_file_FROM_DwCA($occur_info) //not used atm
    {   //print_r($occur_info); exit("\nelix 1\n");
        /*Array(
            [0602fb1aabecdfa65eb898018a7fef2e_10088_6943_ENV] => Array(
                    [occurrenceID] => 0602fb1aabecdfa65eb898018a7fef2e_10088_6943_ENV
                    [taxonID] => 47138010
                )
            [49a463f78f2f1d31877d4bdb1b4e72a1_10088_6943_ENV] => Array(
                    [occurrenceID] => 49a463f78f2f1d31877d4bdb1b4e72a1_10088_6943_ENV
                    [taxonID] => 47138010
                )
        */
        foreach($occur_info as $occurrenceID => $rek) {
            $save = array();
            $save['occurrenceID'] = $rek['occurrenceID'];
            $save['institutionCode']    = @$rek['institutionCode'];
            $save['collectionCode']     = @$rek['collectionCode'];
            $save['catalogNumber']      = @$rek['catalogNumber'];
            $save['establishmentMeans'] = @$rek['establishmentMeans'];
            $save['occurrenceRemarks']  = @$rek['occurrenceRemarks'];
            $save['samplingProtocol']   = @$rek['samplingProtocol'];
            $save['individualCount']    = @$rek['individualCount'];
            $save['locality']           = @$rek['locality'];
            $save['decimalLatitude']    = @$rek['decimalLatitude'];
            $save['decimalLongitude']   = @$rek['decimalLongitude'];
            // and more: https://raw.githubusercontent.com/eliagbayani/EOL-connector-data-files/master/ontology/occurrence_extension_specific.xml
            // print_r($save);
            self::write_to_text($save, 'Occurrences');
            // exit("\n--stop--\n");
        }
    }
    function write_Occurrence_input_file($occur_info)
    {   //print_r($occur_info); exit("\nelix 1\n");
        /*Array(
            [Platanus orientalis] => Array(
                    [occurrenceID] => geng_1
                    [taxonID] => Platanus orientalis
                    [bodyPart] => http://purl.obolibrary.org/obo/PO_0025034
                    [Concentration] => 0.42
                    [measurementUnit] => https://eol.org/schema/terms/picomolpermetersquaredpersecond
                    [measurementRemarks] => production measured per single leaf area
                    [SampleSize] => 
                )
            [Alpinia zerumbet] => Array(
                    [occurrenceID] => Jardine_1
                    [taxonID] => Alpinia zerumbet
                    [bodyPart] => http://purl.obolibrary.org/obo/PO_0025034
                    [Concentration] => 6
                    [measurementUnit] => https://eol.org/schema/terms/picomolpermetersquaredpersecond
                    [measurementRemarks] => production measured per single leaf area
                    [SampleSize] => 
                )*/
        foreach($occur_info as $key => $rek) {
            /* copied template
            $save = array();
            $fields = array_keys($rek);
            foreach($fields as $field) $save[$field] = $rek[$field];
            self::write_to_text($save, 'Occurrences'); */
            self::write_to_text($rek, 'Occurrences');
        }
    }

    function write_Traits_input_file($taxon_main)
    {   /*Array(
            [taxon] => Array(
                    [taxonID] => 1133516
                    [scientificName] => Acanthophoenix crinita
                    [higherClassification] => Arecales|Acanthophoenix|
                    [order] => Arecales
                    [family] => 
                    [genus] => Acanthophoenix
                    [taxonRank] => species
                    [taxonRemarks] => Trait: [ IndexGroup:[Angiosperms] - IndexHC:[.*?\|Arecales\|.*?] ] || source_taxonID: [Acanthophoenix crinita]
                    [canonicalName] => Acanthophoenix crinita
                    [EOLid] => 1133516
                    [taxonMap] => auto
                    [superfamily] => 
                    [old_taxonKey] => 
                    [source_taxonID] => Acanthophoenix crinita
                )
            [occurrences] => Array(
                    [0c90b41e692935f1c2df66ee36c3dfe4] => Array(
                            [occurrenceID] => 0c90b41e692935f1c2df66ee36c3dfe4
                            [taxonID] => 1133516
                            [bodyPart] => 
                        )
                    [476aca6590f19d742ec011fe537fce4a] => Array(
                            [occurrenceID] => 476aca6590f19d742ec011fe537fce4a
                            [taxonID] => 1133516
                            [bodyPart] => http://purl.obolibrary.org/obo/PO_0025034
                        )
            [mof] => Array(
                    [0] => Array(
                            [measurementID] => Kissling_Daniel_738
                            [occurrenceID] => 0c90b41e692935f1c2df66ee36c3dfe4
                            [measurementType] => http://purl.obolibrary.org/obo/FLOPO_0900032
                            [measurementValue] => http://purl.obolibrary.org/obo/FLOPO_0900033
                            [measurementUnit] => 
                            [statisticalMethod] => 
                            [measurementRemarks] => 
                            [source] => https://doi.org/10.5061/dryad.ts45225
                            [referenceID] => https://doi.org/10.1111/1365-2745.12698|https://palmweb.org/cdm_dataportal/reference/b83403f1-0316-4152-bc3b-22cf4f70ce86|https://doi.org/10.1038/s41559-017-0348-7
                        )
                    [1] => Array(
                            [measurementID] => Kissling_Daniel_4301
                            [occurrenceID] => 476aca6590f19d742ec011fe537fce4a
                            [measurementType] => https://www.wikidata.org/entity/Q29688905
                            [measurementValue] => http://purl.obolibrary.org/obo/UBERON_0008260
                            [measurementUnit] => 
                            [statisticalMethod] => 
                            [measurementRemarks] => 
                            [source] => https://doi.org/10.5061/dryad.ts45225
                            [referenceID] => https://doi.org/10.1111/1365-2745.12698|https://palmweb.org/cdm_dataportal/reference/b83403f1-0316-4152-bc3b-22cf4f70ce86|https://doi.org/10.1038/s41559-017-0348-7
                        )
                    )
        */
        /*[taxon] => Array(
                [taxonID] => 1133516
                [scientificName] => Acanthophoenix crinita
                [higherClassification] => Arecales|Acanthophoenix|
                [order] => Arecales
                [family] => 
                [genus] => Acanthophoenix
                [taxonRank] => species
                [taxonRemarks] => Trait: [ IndexGroup:[Angiosperms] - IndexHC:[.*?\|Arecales\|.*?] ] || source_taxonID: [Acanthophoenix crinita]
                [canonicalName] => Acanthophoenix crinita
                [EOLid] => 1133516
                [taxonMap] => auto
                [superfamily] => 
                [old_taxonKey] => 
                [source_taxonID] => Acanthophoenix crinita
            )*/
        $taxon_info = $taxon_main['taxon'];
        $occur_info = $taxon_main['occurrences']; // print_r($occur_info);
        $taxonKey = $taxon_info['taxonKey'];

        // (Dec 9, 2026) association rows: written like trait rows below, with measurementID = associationID, measurementType = associationType,
        // an empty measurementValue and the 3 target columns. Their occurrence row is not a MoF row, so they are added to $measurements.
        $measurements = $taxon_main['mof'];
        foreach(@$taxon_main['associations'] ?: array() as $a) {
            if(!($target = $this->get_association_target((string) @$a['targetOccurrenceID']))) {
                @$this->debug['associations not written']['target occurrence or its taxon not found'][$a['associationID']] = '';
                continue;
            }
            $m = $a;
            $m['measurementID'] = $a['associationID'];
            $m['measurementType'] = (string) @$a['associationType'];
            $m['measurementValue'] = '';
            foreach(array('associationID', 'associationType', 'targetOccurrenceID') as $c) unset($m[$c]);
            $measurements[] = array_merge($m, $target);
            @$this->debug_counts['association rows written to trait.tsv']++;
        }
        foreach($measurements as $m) { //print_r($m); exit;
            /*Array(
                [measurementID] => 36ddcab4209404ea8e04ab43387d04b8_10088_6943_ENV
                [occurrenceID] => 0602fb1aabecdfa65eb898018a7fef2e_10088_6943_ENV
                [measurementOfTaxon] => true
                [measurementType] => http://eol.org/schema/terms/Present
                [measurementValue] => http://www.geonames.org/7729901
                [measurementRemarks] => source text: "but erroneously reported from _Polynesia_ has narrow 0.5–1.5 cm"
                [source] => http://dx.doi.org/10.5479/si.0081024X.17
                [bibliographicCitation] => Grant, Martin Lawrence, Fosberg, F. Raymond, and Smith, Howard M. 1974. "Partial Flora of the Society Islands: Ericaceae to Apocynaceae." Smithsonian Contributions to Botany. 1-85. https://doi.org/10.5479/si.0081024X.17
            )*/
            if(!@$m['measurementID']) continue;
            $occurrenceID = $m['occurrenceID'];
            $occur = $occur_info[$occurrenceID]; //print_r($occur); exit("\nelix 3\n");

            $save = array();

            // /* version 2
            $headers = $this->input_headers('traits'); // (Jan 2, 2027) read once per run, not once per trait row //print_r($headers); exit("\nelix 2\n");
            // (Dec 9, 2026) a dataset with associations: the 3 target columns, after measurementType if traits.tsv doesn't have them.
            // On every row (blank on trait rows), so all rows have the same columns as the header row.
            if(@$this->with_associationsYN) {
                $after = 'measurementType';
                foreach(array('targetTaxonID', 'targetScientificName', 'targetTaxonKey') as $c) {
                    if(!in_array($c, $headers)) $headers = $this->insert_array($headers, $c, $after);
                    $after = $c;
                }
            }

            // (Dec 26, 2026) removed: an old_taxonKey column added to the headers here, after taxonKey. It never reached trait.tsv (old_taxonKey
            // is unset from every trait row below, before write_to_text()), and a trait file without taxonKey printed
            // "[taxonKey] not found, [old_taxonKey] appended at the end" once per row (TRY plant traits: 514,739 lines, Jenkins build 31).

            /*Array(
                [0] => measurementID
                [1] => taxonID
                [2] => scientificName
                [3] => taxonKey
                [4] => infer
                [5] => measurementType
                [6] => measurementValue
                [7] => bodyPart
                [8] => statisticalMethod
                [9] => measurementUnit
                [10] => measurementRemarks
                [11] => source
                [12] => referenceID
            )*/
            foreach($headers as $field) {
                if($field == 'taxonID')             $save['taxonID']        = $taxon_info['source_taxonID'];
                elseif($field == 'taxonKey')        $save['taxonKey']       = $taxon_info['taxonKey'];
                elseif($field == 'scientificName')  $save['scientificName'] = $taxon_info['scientificName'];
                elseif($field == 'old_taxonKey')    $save['old_taxonKey']   = $taxon_info['old_taxonKey'];

                // elseif($field == 'lifeStage')   $save['lifeStage']  = @$occur['lifeStage'];
                // elseif($field == 'sex')         $save['sex']        = @$occur['sex'];
                // elseif($field == 'bodyPart')    $save['bodyPart']   = @$occur['bodyPart'];

                // (Nov 30, 2026) lifeStage, sex, bodyPart: from the MoF row (ConvertNewModel_2DwCA keeps them there, Oct 16), else from its occurrence:
                // the jobs' metadata_recoding step (resource_utility.php) moves them to occurrence_specific.tab, so trait.tsv had them all blank since early Nov.
                elseif(in_array($field, array('lifeStage', 'sex', 'bodyPart'))) $save[$field] = ((string) @$m[$field] !== '') ? $m[$field] : (string) @$occur[$field];

                else                            $save[$field] = @$m[$field];
            }
            // */

            /* version 1
            $save['measurementID']      = $m['measurementID'];
            // $save['occurrenceID']    = $occurrenceID; //optional
            $save['measurementType']    = $m['measurementType'];
            $save['measurementValue']   = $m['measurementValue'];
            $save['measurementRemarks'] = @$m['measurementRemarks'];
            $save['measurementUnit']    = @$m['measurementUnit'];
            $save['statisticalMethod']  = @$m['statisticalMethod'];
            $save['source']             = @$m['source'];
            $save['referenceID']        = @$m['referenceID'];

            $save['taxonID']            = $taxon_info['source_taxonID'];
            $save['taxonKey']           = $taxon_info['taxonKey'];
            $save['scientificName']     = $taxon_info['scientificName'];

            $save['infer'] = '';    // tb:infer if true, paint the branch: taxa descending from the tbTaxonMapping should inherit this trait
            $save['exclude'] = '';  // tb:exclude stop branchpainting: descendant taxa should not inherit this trait            

            $save['lifeStage']  = @$occur['lifeStage'];
            $save['sex']        = @$occur['sex'];
            $save['bodyPart']   = @$occur['bodyPart'];
            */
            // (Dec 22, 2026) a value the convert took from the Data Managers' occurrences file (e.g. Biochemistry's measurementUnit, measurementRemarks,
            // or bodyPart via its occurrence) is left out: trait.tsv stays as the Data Managers gave it. occurrence.tsv carries those values.
            foreach(@$this->occ_filled[(string) $m['measurementID']] ?: array() as $field => $blank) if(array_key_exists($field, $save)) $save[$field] = '';
            if(isset($save['old_taxonKey'])) unset($save['old_taxonKey']); //one place to exclude old_taxonKey from trait.tsv
            self::write_to_text($save, 'Traits');
        }
    }
    const TB_FILE_NAMES = array('Taxon' => 'taxon.tsv', 'Traits' => 'trait.tsv', 'Occurrences' => 'occurrence.tsv'); // (Dec 24, 2026) the new names (were Taxon.tsv, Traits.tsv, Occurrences.tsv), as on Zenodo without .gz
    private function write_to_text($rec, $kind)
    {
        $file = $this->TB_folder . "/$this->resource_id/input_files/" . (self::TB_FILE_NAMES[$kind] ?? "$kind.tsv"); 
        if(!file_exists($file)) {
            $f = Functions::file_open($file, "w");
            $headers = array_keys($rec);
            fwrite($f, implode("\t", $headers)."\n");
            fwrite($f, implode("\t", $rec)."\n");
        }
        else {
            $f = Functions::file_open($file, "a");
            fwrite($f, implode("\t", $rec)."\n");
        }
        fclose($f);
        /* debug
        if($kind == 'Taxon') { print_r($headers); print_r($rec); exit("\n[$file]\nelix 4\n"); }
        */
    }
    function get_source_taxonID($taxonRemarks)
    {   //Trait: [ IndexGroup:[Angiosperms] - IndexHC:[.*?\|Asclepias\|.*?] ] || source_taxonID: [bb345e46c7900f99efefd82ecf42a8fd]
        if(preg_match("/source_taxonID\: \[(.*?)\]/ims", $taxonRemarks, $a)) return $a[1];
    }
    function get_taxonKey_infer_exclude($str)
    {   //e.g. 'dark period only || {"taxonKey":","infer":"TRUE","exclude":"} || blablabla'
        //  -> array('taxonKey' => '', 'infer' => 'TRUE', 'exclude' => '')
        //the {...} part is not always valid JSON: an empty value can be written as a single quote, e.g. "taxonKey":"
        $final = array('taxonKey' => '', 'infer' => '', 'exclude' => '');
        foreach(explode("||", $str) as $part) {
            $part = trim($part);
            if(!preg_match("/^\{(.*)\}$/s", $part, $a)) continue; //only the {...} part
            if(is_array($json = json_decode($part, true))) $pairs = $json; //valid JSON
            else { //split on the commas that start a new "key":
                $pairs = array();
                foreach(preg_split('/,(?="\w+":)/', $a[1]) as $pair) {
                    if(preg_match('/^\s*"(\w+)"\s*:\s*(.*?)\s*$/s', $pair, $b)) $pairs[$b[1]] = preg_replace('/^"|"$/', '', $b[2]); //strip enclosing quotes; a lone " becomes ''
                }
            }
            foreach(array_keys($final) as $key) {
                if(isset($pairs[$key])) $final[$key] = trim((string) $pairs[$key]);
            }
        }
        return $final;
    }
    function check_file_integrity($concept_id, $basename)
    {   //e.g. (23067562, 'taxon')  -> duplicate taxonID values in      TB_files/23067562_Bioc_and_Natu_Prod/input_files/taxon.txt
        //     (23067562, 'traits') -> duplicate measurementID values in TB_files/23067562_Bioc_and_Natu_Prod/input_files/traits.tsv
        //     (23067562, 'occurrence') -> duplicate occurrenceID values in TB_files/23067562_Bioc_and_Natu_Prod/input_files/occurrences.txt
        //reported on screen and in $this->debug (written to the debug file at the end of GenerateTB_FilesAPI::start())
        //returns array(id => array(line numbers)) of the duplicates, empty array if none, false if file/column not found
        $columns = array('taxon' => 'taxonID', 'traits' => 'measurementID', 'occurrence' => 'occurrenceID', 'occurrences' => 'occurrenceID');
        if(!($column = @$columns[$basename])) { echo "\ncheck_file_integrity(): no check defined for [$basename]\n"; return false; }
        if(!($file = $this->get_generic_file_path($concept_id, $basename))) return false;
        if(!($headers = $this->get_headers($concept_id, $basename))) return false; //short names e.g. 'taxonID'
        if(($index = array_search($column, $headers, true)) === false) { echo "\nColumn [$column] not found in [".basename($file)."]\n"; return false; }

        //for detecting stray header rows inside the data, e.g. occurrences.txt line 158: "measurementID  taxonID  BodyPart  Concentration  Unit  Remarks"
        $header_names = array_map('strtolower', $headers);
        $id_names = array('taxonid', 'measurementid', 'occurrenceid', 'scientificname');

        //traits only: a blank measurementValue (strlen == 0, so 0 is not blank) is reported, not dropped: the row is kept in trait.tsv, e.g. Algae 23072529: Matishov_41.
        //  (Dec 14, 2026) Only a job that runs metadata recoding (MetaRecodingAPI) drops such a trait from its archive, e.g. Locomotion 23072941: Hatt_4 (Nov 2026, since fixed in the data).
        $value_index = ($basename == 'traits') ? array_search('measurementValue', $headers, true) : false;

        $lines = array(); $header_rows = array(); $blank_values = array(); $line_no = 0; $header_done = false;
        $fh = fopen($file, "r");
        while(($line = fgets($fh)) !== false) {
            $line_no++;
            $line = rtrim($line, "\r\n");
            if($line === '') continue;
            if(!$header_done) { $header_done = true; continue; } //1st non-blank line is the header
            $values = explode("\t", $line);
            $id = trim((string) @$values[$index]);
            // a header-like row: its ID value is a column name, or 2+ of its values are names of this file's columns
            $names = array_map(fn($v) => strtolower($this->small_field(trim($v))), array_filter($values, fn($v) => trim($v) !== ''));
            if(in_array(strtolower($id), $id_names) || count(array_intersect($names, $header_names)) >= 2) {
                $header_rows[$line_no] = $line;
                continue; //not counted as a duplicate ID
            }
            if($value_index !== false && strlen((string) @$values[$value_index]) == 0) $blank_values[$line_no] = $id;
            if($id === '') continue;
            $lines[$id][] = $line_no;
        }
        fclose($fh);

        if($header_rows) {
            $warning = "ERROR: ".count($header_rows)." header-like row(s) found inside the data of [".basename($file)."]";
            echo "\n$warning See " . $this->checkErrors_hint() . ".\n";
            $topic = "$warning -- concept_id $concept_id";
            foreach($header_rows as $no => $row) $this->debug[$topic]["line $no"][str_replace("\t", " | ", $row)] = '';
        }

        if($blank_values) {
            $warning = "WARNING: ".count($blank_values)." row(s) with a blank measurementValue in [".basename($file)."]: kept as they are; the Data Managers may want to fill in or delete these values";
            echo "\n$warning. See " . $this->checkErrors_hint() . ".\n";
            $topic = "$warning -- concept_id $concept_id";
            foreach($blank_values as $no => $id) $this->debug[$topic]["line $no"]["measurementID: ".($id === '' ? '(blank)' : $id)] = '';
        }
        elseif($value_index !== false) echo "\nNo blank measurementValue in [".basename($file)."]\n";

        $dups = array_filter($lines, fn($a) => count($a) > 1);
        if($dups) {
            $warning = "WARNING: ".count($dups)." duplicate $column value(s) in [".basename($file)."]";
            echo "\n$warning See " . $this->checkErrors_hint() . ".\n";
            $topic = "$warning -- concept_id $concept_id"; //same text as the screen warning, so it can be searched in the debug file
            foreach($dups as $id => $nos) $this->debug[$topic][$id]["lines: ".implode(", ", $nos)] = '';
        }
        else echo "\nNo duplicate $column in [".basename($file)."]\n";
        return $dups;
    }
    function checkErrors_file()
    {   // (Dec 8, 2026) full path of this run's checkErrors report, as written by Functions::start_print_debug() at the end of GenerateTB_FilesAPI::start()
        // e.g. [CONTENT_RESOURCE_LOCAL_PATH]/TB_files/23072941_Locomotion_TraitBank/debug/23072941_checkErrors_debug_2026-12-08.txt
        $folder = @$this->debug_folder ?: $this->TB_folder;
        return $folder . '/' . $this->concept_id . '_checkErrors_debug_' . date('Y-m-d') . '.txt';
    }
    function checkErrors_hint()
    {   // (Dec 8, 2026) the report's path relative to TB_files/, for on-screen messages
        // e.g. "[23072941_Locomotion_TraitBank/debug/23072941_checkErrors_debug_2026-12-08.txt]"
        $file = $this->checkErrors_file();
        $tb   = rtrim($this->TB_folder, '/') . '/';
        return '[' . (strpos($file, $tb) === 0 ? substr($file, strlen($tb)) : $file) . ']';
    }
    function get_concept_id_from_resource_id($resource_id)
    {   //resource_id e.g. "23067562_Bioc_and_Natu_Prod_TraitBank"
        $arr = explode("_", $resource_id);
        $concept_id = $arr[0];
        if(is_numeric($concept_id)) return $concept_id;
        return false;
    }
    function zip_TB_folder($resource_id)
    {   //resource_id e.g. "22943003_Palm_TraitBank"
        //zips [TB_files/22943003_Palm_TraitBank/] into [TB_files/22943003_Palm_TraitBank.zip], excluding its temp/ folder
        $TB_folder = CONTENT_RESOURCE_LOCAL_PATH . 'TB_files';
        $source = "$TB_folder/$resource_id";
        $destination = "$TB_folder/$resource_id.zip";
        if(!is_dir($source)) { echo "\nERROR: folder not found [$source]\n"; return false; }
        if(file_exists($destination)) unlink($destination);
        $cmd = "cd " . escapeshellarg($TB_folder) . " && zip -rq " . escapeshellarg("$resource_id.zip") . " " . escapeshellarg($resource_id) . " -x " . escapeshellarg("$resource_id/temp/*") . " " . escapeshellarg("$resource_id/neo4j_analyzed/*") . " " . escapeshellarg("$resource_id/debug/*"); // (Dec 7, 2026) analyze_MoF's reports aren't zipped; (Dec 8, 2026) nor the debug/ reports
        shell_exec($cmd);
        if(file_exists($destination)) { echo "\nZip created: [$destination]\n"; return $destination; }
        echo "\nERROR: zip not created [$destination]\n";
        return false;
    }
    function occurrence_filled_fields($concept_id, $occ_info)
    {   /* (Dec 22, 2026) measurementID => the fields of that trait row the convert filled from the Data Managers' occurrences file
           (ConvertNewModel_2DwCA::load_source_occurrences(): occurrenceID = measurementID, where the trait row has no value of its own).
           Read from the raw traits.tsv, the same rule (occurrence_values_to_carry()). E.g. Biochemistry: geng_1 => measurementUnit, measurementRemarks */
        if(!$occ_info) return array();
        if(!($traits = $this->get_generic_file_path($concept_id, 'traits', false))) return array(); //3rd param is: $processedYN
        require_library('connectors/ConvertNewModel_2DwCA');
        $func = new ConvertNewModel_2DwCA(false, array());
        $func->source_occ = $occ_info;
        $filled = (array) $func->process_table($traits, 'occurrence_filled_fields');
        $n = 0; foreach($filled as $fields) $n += count($fields);
        echo "\ntrait.tsv: " . number_format($n) . " value(s) on " . number_format(count($filled)) . " row(s) came from the occurrences file (in the DwCA, not in trait.tsv)\n";
        return $filled;
    }
    function get_orig_input_file($concept_id, $what) //$what is 'taxon' 'occurrence'
    {
        require_library('connectors/ConvertNewModel_2DwCA');
        $func = new ConvertNewModel_2DwCA(false, array());
        $final = array();

        if($what == 'taxon') {
            if (!($local = $this->get_generic_file_path($concept_id, 'taxon', false))) exit("\nERROR: No taxon.tsv\n"); //3rd param is: $processedYN
            else $final = $func->process_table($local, 'build_taxon_info');
            echo "\norig_taxon_input_file: ".count($final)."\n";
        }
        elseif($what == 'occurrence') {
            if (!($local = $this->get_generic_file_path($concept_id, 'occurrence', false))) return array(); //exit("\nERROR: No occurrence.tsv\n"); //3rd param is: $processedYN
            else $final = $func->process_table($local, 'build_occurrence_info');
            echo "\norig_occurrence_input_file: ".count($final)."\n";
        }
        else exit("\nERROR: input file not defined.\n");

        return $final;
    }
    function xxxget_citation_from_CrossRef($doi)
    {   // e.g. "https://doi.org/10.1126/science.233.4770.1314" (also "10.1126/..." or "doi:10.1126/...") ->
        // "Dacey, J. W. H., & Wakeham, S. G. (1986). Oceanic Dimethylsulfide: Production During Zooplankton Grazing on Phytoplankton. Science, 233(4770), 1314-1316. https://doi.org/10.1126/science.233.4770.1314"
        // APA-like; parts missing in CrossRef are left out. Returns false if the DOI is not found in CrossRef.
        $doi = trim((string) $doi);
        $doi = preg_replace('#^(https?://(dx\.)?doi\.org/|doi:\s*)#i', '', $doi);
        if(!preg_match('#^10\.\d{4,}/\S+$#', $doi)) { echo "\nNot a DOI: [$doi]\n"; return false; }

        $options = array('resource_id' => 'crossref', 'expire_seconds' => false, // a published record rarely changes; cache never expires
                         'timeout' => 60, 'download_attempts' => 2, 'download_wait_time' => 1000000,
                         'user_agent' => 'EOL-connector/1.0',
                         'validation_regex' => '"status":"ok"'); // only use cache if it is a real CrossRef record
        $url = "https://api.crossref.org/works/" . rawurlencode($doi);
        if(!($json = Functions::lookup_with_cache($url, $options))) { echo "\nCrossRef: no record for [$doi]\n"; return false; }
        $m = @json_decode($json, true)['message'];
        if(!$m) return false;
        $clean = fn($str) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $str), ENT_QUOTES | ENT_HTML5, 'UTF-8'))); // titles may have <i>, <sub>, &amp;

        // Authors: "Family, G. N." -- or the organization name
        $authors = array();
        foreach(@$m['author'] ?? array() as $a) {
            if($family = $clean(@$a['family'])) {
                $initials = array();
                foreach(preg_split('/\s+/', $clean(@$a['given']), -1, PREG_SPLIT_NO_EMPTY) as $name) { // "John W. H." -> "J. W. H."; "Jean-Paul" -> "J.-P."
                    $initials[] = implode('-', array_map(fn($p) => mb_strtoupper(mb_substr($p, 0, 1)) . '.', explode('-', $name)));
                }
                $authors[] = $initials ? "$family, " . implode(' ', $initials) : $family;
            }
            elseif($name = $clean(@$a['name'])) $authors[] = $name;
        }
        if(count($authors) > 1) $authors_str = implode(', ', array_slice($authors, 0, -1)) . ', & ' . end($authors);
        else                    $authors_str = (string) @$authors[0];

        $year      = @$m['issued']['date-parts'][0][0] ?: @$m['published']['date-parts'][0][0];
        $title     = $clean(@$m['title'][0]);
        $container = $clean(@$m['container-title'][0]); // journal, or the book title for a chapter
        $volume    = $clean(@$m['volume']);
        $issue     = $clean(@$m['issue']);
        $pages     = $clean(@$m['page']);
        $publisher = $clean(@$m['publisher']);
        $type      = (string) @$m['type'];

        // Assemble: Authors (Year). Title. Container, Volume(Issue), Pages. [Publisher.] https://doi.org/DOI
        $parts = array();
        if($authors_str) $parts[] = $authors_str . ($year ? " ($year)." : (str_ends_with($authors_str, '.') ? '' : '.')); // keep the last initial's '.', e.g. "S. G. (1986)."
        elseif($year)    $parts[] = "($year).";
        if($title) $parts[] = rtrim($title, '.') . '.';
        $source = $container;
        if($volume) $source .= ($source ? ', ' : '') . $volume . ($issue ? "($issue)" : '');
        elseif($issue) $source .= ($source ? ', ' : '') . "($issue)";
        if($pages) $source .= ($source ? ', ' : '') . $pages;
        if($source) $parts[] = "$source.";
        if($publisher && in_array($type, array('book', 'book-chapter', 'edited-book', 'monograph', 'reference-book', 'report'))) $parts[] = rtrim($publisher, '.') . '.';
        $parts[] = "https://doi.org/" . (@$m['DOI'] ?: $doi);
        return implode(' ', $parts);
    }
}
?>