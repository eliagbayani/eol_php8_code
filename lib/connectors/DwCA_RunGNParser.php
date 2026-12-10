<?php
namespace php_active_record;
/* connector: [called from DwCA_Utility.php, which is called from run_gnparser_dwca.php] 
These ff. workspaces work together:
- generate_higherClassification_8.code-workspace
- DHConnLib_8.code-workspace
- GNParserAPI_8.code-workspace
- DwCA_MatchTaxa2DH.code-workspace
- UseEOLidInTaxon.code-workspace
- GenerateCSV_4Neo4j.code-workspace
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class DwCA_RunGNParser
{
    function __construct($archive_builder, $resource_id, $archive_path, $params = array())
    {
        $this->resource_id = $resource_id;
        $this->params = $params; //print_r($params); exit("\nelix 0\n");
        $this->archive_builder = $archive_builder;
        $this->archive_path = $archive_path;
        $this->download_options = array('cache' => 1, 'resource_id' => $resource_id, 'expire_seconds' => 60*60*24*1, 'download_wait_time' => 500000, 'timeout' => 10800, 'download_attempts' => 1, 'delay_in_minutes' => 1);
        // $this->paths['wikidata_hierarchy'] = 'https://github.com/eliagbayani/EOL-connector-data-files/raw/master/wikidata/wikidataEOLidMappings.txt';
        $this->service['GNParser'] = 'https://parser.globalnames.org/api/v1/';
        /*
        --------------------------------------------------- Used latest gnparser (as of 18Jul2025) from:
        https://github.com/gnames/gnparser/releases/tag/v1.11.6
        https://github.com/gnames/gnparser/releases/download/v1.11.6/gnparser-v1.11.6-linux-arm.tar.gz
        https://github.com/gnames/gnparser/releases/download/v1.11.6/gnparser-v1.11.6-linux-arm.tar.gz
        ---------------------------------------------------
        Install gnparser in command line: https://github.com/gnames/gnparser/blob/master/README.md#installation

        gnparser file -f json-compact --input step3_scinames.txt --output step3_gnparsed.txt
        gnparser name -f simple 'Tricornina (Bicornina) jordan, 1964'
        gnparser name -f simple 'Ceroputo pilosellae Šulc, 1898'
        gnparser name -f simple 'The Myxobacteria'
        */
        /* Name matching process using rank information https://github.com/EOL/ContentImport/issues/33 */
        /* It's best to use the simple canonicals for all taxa except for those of rank subgenera, sections, and subsections. 
        For taxa with these ranks, we want to use the full canonicals.
        */
        $this->ranks_to_use_full_canonicals = array("subgenera", "subgenus", "sections", "section", "subsections", "subsection"); //used before detailed entire workflow
        $this->ranks_to_use_full_canonicals = array("subgenus", "section", "subsection", "section botany", "subsection botany"); //strictly followed Katja
        $this->ranks_to_use_full_canonicals[] = "subgenera";    //Eli's initiative, from old instruction
        $this->ranks_to_use_full_canonicals[] = "sections";     //Eli's initiative, plural
        $this->ranks_to_use_full_canonicals[] = "subsections";  //Eli's initiative, plural

        $this->debug = array();

        $temp = CONTENT_RESOURCE_LOCAL_PATH . 'neo4j_debug'; if(!is_dir($temp)) mkdir($temp);
        $this->neo4j_debug_folder = $temp;        
    }
    /*================================================================= STARTS HERE ======================================================================*/
    function start($info)
    {
        $tables = $info['harvester']->tables; // print_r($tables); exit;
        $extensions = array_keys($tables); //print_r($extensions); exit;
        $tbl = "http://rs.tdwg.org/dwc/terms/taxon";
        $meta = $tables[$tbl][0];

        // /* ---------- Initialize so ancestry look-up is possible
        require_library('connectors/DHConnLib_TB');
        $this->func = new DHConnLib_TB(1, $meta->file_uri);
        $this->func->initialize_get_ancestry_func();
        echo "\nmeta file uri: [$meta->file_uri]\n";
        // for testing... worked OK
        // $eol_id = '420831'; //Ensitellops protextus -> from WoRMS - works OK
        // $eol_id = '264'; //Adiscanthus fusciflorus Ducke -> from Brazilian Flora - works OK
        // if($ancestry = $this->func->get_ancestry_of_taxID($eol_id)) {
        //     print_r($ancestry); //worked OK
        //     foreach($ancestry as $id) print_r(@$this->func->taxID_info[$id]);
        // }
        // else echo "\nNo ancestry\n";
        // exit("\nstop muna...\n");
        // ---------- */
        /*Array(
            [0] => http://rs.tdwg.org/dwc/terms/taxon
        )*/
        self::trim_references($tables); // (Dec 2, 2026) before the taxon pass, which drops the removed referenceIDs from the taxa
        self::process_table($meta, 'write_archive');
        self::write_media($tables);
        self::references_summary();
        Functions::start_print_debug($this->debug, $this->resource_id."_gnparser", $this->neo4j_debug_folder, array("Dataset: {$this->resource_id}")); // (Dec 10, 2026) always written, starting with when this run was
    }
    /* ---------- (Dec 2, 2026) reference.tab keeps only the references used as referenceID by the MoF, associations or occurrences.
    A reference used only by media and/or taxa, or by nothing, is removed, and its ID is dropped from the media and taxon referenceID values
    (the other IDs stay; the row stays even if its referenceID ends up blank). Report: neo4j_debug/[resource_id]_references_removed_[date].tsv
    DwCA_Utility doesn't carry over reference.tab and media for this step (DwCA_Utility::GNPARSER_OWN_ROWTYPES); they are written here. */
    private function trim_references($tables)
    {
        $this->ref_removed = array(); $this->ref_stats = false; $this->ref_cleaned = array('media' => 0, 'taxon' => 0);
        $ref_tbl = false;
        foreach(array("http://eol.org/schema/reference/reference", "http://rs.gbif.org/terms/1.0/reference") as $tbl) if(@$tables[$tbl][0]) { $ref_tbl = $tbl; break; }
        if(!$ref_tbl) { echo "\nreference.tab: none in this DwCA; nothing to trim.\n"; return; }
        require_library('connectors/AnalyzeMoF_API'); // its split_reference_ids(): "a;b", "a|b", "a; b"; the ';' of an old-style DOI (...CO;2) isn't a separator
        $use = array(); // [id][trait|media|taxon]
        $from = array("http://rs.tdwg.org/dwc/terms/measurementorfact" => 'trait', "http://eol.org/schema/association" => 'trait', "http://rs.tdwg.org/dwc/terms/occurrence" => 'trait',
                      "http://eol.org/schema/media/document" => 'media', "http://rs.tdwg.org/dwc/terms/taxon" => 'taxon');
        foreach($from as $tbl => $who) {
            if(!($meta = @$tables[$tbl][0])) continue;
            foreach(self::read_rows($meta) as $rec) {
                foreach(AnalyzeMoF_API::split_reference_ids((string) @$rec['http://eol.org/schema/reference/referenceID']) as $id) $use[$id][$who] = '';
            }
        }
        $s = array('in' => 0, 'kept' => 0, 'kept_also_media_taxa' => 0, 'only media' => 0, 'only taxa' => 0, 'media and taxa' => 0, 'used by nothing' => 0, 'report' => '');
        $removed_rows = array();
        foreach(self::read_rows($tables[$ref_tbl][0]) as $rec) { $s['in']++;
            $id = (string) @$rec['http://purl.org/dc/terms/identifier'];
            $u = (array) @$use[$id];
            if(isset($u['trait'])) {
                $s['kept']++; if(isset($u['media']) || isset($u['taxon'])) $s['kept_also_media_taxa']++;
                $o = new \eol_schema\Reference();
                foreach($rec as $uri => $val) { $field = self::get_field_from_uri($uri); $o->$field = $val; }
                $this->archive_builder->write_object_to_file($o);
                continue;
            }
            if(isset($u['media']) && isset($u['taxon'])) $used_by = 'media and taxa';
            elseif(isset($u['media']))                   $used_by = 'only media';
            elseif(isset($u['taxon']))                   $used_by = 'only taxa';
            else                                         $used_by = 'used by nothing';
            $s[$used_by]++;
            $this->ref_removed[$id] = '';
            $removed_rows[] = array($id, str_replace(array('only ', 'used by '), '', $used_by), str_replace(array("\t", "\n", "\r"), ' ', (string) @$rec['http://eol.org/schema/reference/full_reference']));
        }
        if($removed_rows) {
            $file = $this->neo4j_debug_folder . '/' . $this->resource_id . '_references_removed_' . date('Y-m-d') . '.tsv';
            $fh = fopen($file, 'w');
            fwrite($fh, implode("\t", array('referenceID', 'used_by', 'full_reference')) . "\n");
            foreach($removed_rows as $r) fwrite($fh, implode("\t", $r) . "\n");
            fclose($fh);
            $s['report'] = $file;
        }
        $this->ref_stats = $s;
    }
    private function drop_removed_ref_ids($value, $table)
    {   // the referenceID value without the removed IDs, joined with "; "; counted if it changed
        if(!$this->ref_removed || (string) $value === '') return $value;
        $ids = AnalyzeMoF_API::split_reference_ids((string) $value);
        $kept = array_values(array_filter($ids, fn($id) => !isset($this->ref_removed[$id])));
        if(count($kept) == count($ids)) return $value;
        $this->ref_cleaned[$table]++;
        return implode('; ', $kept);
    }
    private function write_media($tables)
    {   // carried over as DwCA_Utility::carry_over() does (a Text object with a blank description is skipped), minus the removed referenceIDs
        if(!($meta = @$tables["http://eol.org/schema/media/document"][0])) return;
        echo "\nwrite_media: [$meta->file_uri]...\n";
        $k = 'http://eol.org/schema/reference/referenceID';
        foreach(self::read_rows($meta) as $rec) {
            if(isset($rec[$k])) $rec[$k] = self::drop_removed_ref_ids($rec[$k], 'media');
            $o = new \eol_schema\MediaResource();
            foreach($rec as $uri => $val) { $field = self::get_field_from_uri($uri); $o->$field = $val; }
            if($o->type == 'http://purl.org/dc/dcmitype/Text' && !$o->description) continue;
            $this->archive_builder->write_object_to_file($o);
        }
    }
    private function references_summary()
    {
        if(!($s = $this->ref_stats)) return;
        $n = fn($x) => number_format($x);
        $removed = $s['in'] - $s['kept'];
        echo "\n" . str_repeat('-', 100);
        echo "\nreference.tab: " . $n($s['in']) . " rows in -> " . $n($s['kept']) . " kept, " . $n($removed) . " removed";
        echo "\n  kept: used by MoF, associations or occurrences: " . $n($s['kept']) . " (also used by media or taxa: " . $n($s['kept_also_media_taxa']) . ")";
        echo "\n  removed: only media: " . $n($s['only media']) . " | only taxa: " . $n($s['only taxa']) . " | media and taxa: " . $n($s['media and taxa']) . " | used by nothing: " . $n($s['used by nothing']);
        echo "\nreferenceID cleaned in media rows: " . $n($this->ref_cleaned['media']) . " | taxon rows: " . $n($this->ref_cleaned['taxon']);
        echo "\nreport: " . ($s['report'] ? $s['report'] : "none (nothing removed)");
        echo "\n" . str_repeat('-', 100) . "\n";
    }
    private function read_rows($meta)
    {   // the rows of a table, keyed by the full term URIs
        $i = 0;
        foreach(new FileIterator($meta->file_uri) as $line => $row) { $i++;
            if($meta->ignore_header_lines && $i == 1) continue;
            if(!$row) continue;
            $tmp = explode("\t", $row);
            $rec = array(); $k = 0;
            foreach($meta->fields as $field) {
                if(!$field['term']) continue;
                $rec[$field['term']] = trim((string) @$tmp[$k]);
                $k++;
            }
            yield $rec;
        }
    }
    private function process_table($meta, $what)
    {   //print_r($meta);
        echo "\nprocess_table: [$what] [$meta->file_uri]...\n"; $i = 0;
        foreach(new FileIterator($meta->file_uri) as $line => $row) { $i++;
            if(($i % 10000) == 0) echo "\n".number_format($i)." - ";
            if($meta->ignore_header_lines && $i == 1) continue;
            if(!$row) continue;
            // $row = Functions::conv_to_utf8($row); //possibly to fix special chars. but from copied template
            $tmp = explode("\t", $row);
            $rec = array(); $k = 0;
            foreach($meta->fields as $field) {
                if(!$field['term']) continue;
                $rec[$field['term']] = $tmp[$k];
                $k++;
            }
            $rec = Functions::shorten_record($rec); // print_r($rec); exit;
            /*Array(
                [taxonID] => 12
                [http://rs.tdwg.org/ac/terms/furtherInformationURL] => http://reflora.jbrj.gov.br/reflora/listaBrasil/FichaPublicaTaxonUC/FichaPublicaTaxonUC.do?id=FB12
                [http://rs.tdwg.org/dwc/terms/acceptedNameUsageID] => 
                [http://rs.tdwg.org/dwc/terms/parentNameUsageID] => 120181
                [scientificName] => Agaricales
                [http://rs.tdwg.org/dwc/terms/namePublishedIn] => 
                [http://rs.tdwg.org/dwc/terms/kingdom] => Fungi
                [http://rs.tdwg.org/dwc/terms/phylum] => Basidiomycota
                [http://rs.tdwg.org/dwc/terms/class] => 
                [http://rs.tdwg.org/dwc/terms/order] => Agaricales
                [http://rs.tdwg.org/dwc/terms/family] => 
                [genus] => 
                [taxonRank] => order
                [scientificNameAuthorship] => 
                [http://rs.tdwg.org/dwc/terms/taxonomicStatus] => accepted
                [http://purl.org/dc/terms/modified] => 2018-08-10 11:58:06.954
            )*/

            if(isset($rec['referenceID'])) $rec['referenceID'] = self::drop_removed_ref_ids($rec['referenceID'], 'taxon'); // (Dec 2, 2026) see trim_references()

            // /* Not recognized fields e.g. WoRMS2EoL.zip
            if(isset($rec['rights'])) unset($rec['rights']);
            if(isset($rec['rightsHolder'])) unset($rec['rightsHolder']);
            // */

            if($what == 'write_archive') {
                // /* assign canonical name
                $taxonID = $rec['taxonID'];
                $scientificName = $rec['scientificName'];
                $taxonRank = @$rec['taxonRank'];
                
                /* working but too many calls; not ideal
                $rec['canonicalName'] = self::lookup_canonical_name($scientificName, 'simple');
                */
                
                // ---------- new block START
                $proceed_compute_4canonicalName = false;
                if($this->params['resource_type'] == 'TB_dwca') { //TraitBank datasets from Zenodo
                    if(@$rec['canonicalName']) {}
                    else $proceed_compute_4canonicalName = true;                                            
                }
                else $proceed_compute_4canonicalName = true; //legacy dwca e.g. FishBase, Wikipedia inferred GloBI
                if($proceed_compute_4canonicalName) { //print_r($rec); exit("\nnag proceed\n");
                    $val = '';
                        if($val = self::resubmit_gnparser_if_applicable($scientificName, $taxonRank)) {}
                    elseif($val = self::evaluate_name_and_rank($scientificName, $taxonRank, $rec)) {}
                    $rec['canonicalName'] = $val;
                }
                // ---------- new block END
                // */

                if($this->params['resource_type'] != 'TB_dwca') {
                    // /* New May 15,2026: If blank rank and canonical has 2 words, set taxonRank to 'species'
                    if(!$taxonRank) {
                        $rec = self::guess_taxonRank_from_canonicalName($rec);
                    }
                    // */
                }

                $o = new \eol_schema\Taxon();
                $uris = array_keys($rec); 
                $uris = self::move_an_element_to_last('higherClassification', $uris);
                foreach($uris as $uri) {
                    $field = self::get_field_from_uri($uri);
                    $o->$field = $rec[$uri];
                }
                // print_r($uris); print_r($rec); print_r($o); exit("\nInvestigate...\n");

                /* good debug: limit the no. of taxa
                if(in_array($o->scientificName, array('Archaeognatha', 'Coleoptera'))) $this->archive_builder->write_object_to_file($o);
                */
                $this->archive_builder->write_object_to_file($o);
            }
            // if($i >= 5) break;
        }
    }
    private function move_an_element_to_last($target, $array)
    {   
        $key = array_search($target, $array); // 1. Find the current key of the URL
        if ($key !== false) {
            unset($array[$key]); // 2. Remove it from its current position
            $array[] = $target; // 3. Append it to the very end
            $array = array_values($array); // 4. Re-index keys sequentially (0, 1, 2...) instead of leaving a gap at [5]
        }
        return $array;
    }
    private function guess_taxonRank_from_canonicalName($rec)
    {
        if($canonical = @$rec['canonicalName']) {
            if(str_word_count($canonical) == 2) $rec['taxonRank'] = 'species';
        }
        return $rec;
    }
    private function evaluate_name_and_rank($scientificName, $taxonRank, $rec)
    {
        $gnparser_type = "simple";
        if(in_array($taxonRank, $this->ranks_to_use_full_canonicals)) $gnparser_type = "full";
        else {  
            /* names like these should get the full canonicals
                "Oscillatoria sect. Prolificae"
                "Heuchera flabellifolia var. subsecta Rosend., Butters & Lakela"
                "Acetobacter (subgen. Acetobacter) aceti"
                "Ochthebius (Subgenus) queenslandicus Hansen, M., 1998"
            */
            // ("subgenera", "subgenus", "sections", "section", "subsections", "subsection");
            $words = array("sect.", " section ", "subsect", "subgen.", "(subgenus)", " subgenus ");
            foreach($words as $word) {
                if(stripos($scientificName, $word) !== false) $gnparser_type = "full"; //string is found
            }
        }

        $canonical = self::run_gnparser($scientificName, $gnparser_type);
        if(!$canonical) {
            $this->debug["investigate 2: blank canonical"]["sn:[$scientificName] r:[$taxonRank] cn:[$canonical]"] = '';
            return "";
        }
        $canonical = trim($canonical);
        /* 2. If the full canonical for a subgenus, section (aka section botany or section zoology), 
        or subsection (aka subsection botany or subsection zoology) is of the form (A subgen. B | A sect. B | A subsect. B) respectively, 
        we have the right canonical for the taxon, and we can stop there.
        */

        // if(in_array($taxonRank, array("subgenus", "section", "subsection"))) {
        if(in_array($taxonRank, $this->ranks_to_use_full_canonicals)) {        
            if(stripos($canonical, " ") !== false) {} //not 1 word //string is found
            else {
                /* option 1:
                However, if the full canonical is just a simple one-part name, we are missing information. 
                If possible, we should get this information from the parent taxon. 
                For our purposes, the proper canonical for a subgenus, section, or subsection 
                is usually of the form: Canonical of the parent taxa subgen.| sect. |subsect. simple canonical of the subgenus/section/subsection.
                */
                if($taxonRank == 'subgenus') {
                    if($genus = @$rec['genus']) {
                        $canonical_of_parent = self::run_gnparser($genus, 'simple');
                        $canonical_of_subgenus = self::run_gnparser($scientificName, 'simple');
                        $canonical = "$canonical_of_parent subgen. $canonical_of_subgenus";
                        $this->debug["trio_1: got parent genus; rank = subgenus"]["[$scientificName][$taxonRank][$canonical]"] = '';
                        return $canonical;
                    }
                }
                if($canonical_of_parent = self::get_canonical_of_parent($scientificName, $taxonRank, $rec)) {
                    $canonical_of_subgenus_or_section_or_subsection = self::run_gnparser($scientificName, 'simple');
                    $middle = self::get_middle_part($taxonRank); //either "subgen." or "sect." or "subsect."
                    $canonical = "$canonical_of_parent $middle $canonical_of_subgenus_or_section_or_subsection";
                    $this->debug["trio_2"]["[$scientificName][$taxonRank][$canonical]"] = '';
                    return $canonical;
                }
                else {
                    $this->debug["investigate 1: wrong canonical for trio. Cannot get its parent."]["sn:[$scientificName] r:[$taxonRank] cn:[$canonical]"] = '';
                }
            }
        }
        return $canonical;
    }
    private function get_canonical_of_parent($scientificName, $taxonRank, $rec)
    {
        if($taxonID = $rec['taxonID']) {
            if($parent_id = self::get_parent_id_given_taxonID($taxonID)) {
                if($rek = @$this->func->taxID_info[$parent_id]) { // print_r($rek);
                    /*Array(
                        [pID] => urn:lsid:marinespecies.org:taxname:156852
                        [r] => species
                        [n] => Ensitellops protextus (Conrad, 1841)
                    )*/
                    if($parent_sciname = @$rek['n']) {
                        $canonical_of_parent = self::run_gnparser($parent_sciname, 'simple');
                        return $canonical_of_parent;
                    }
                    echo("\n-=-=-=-=-=-=-=-=-=-=\nCheck muna, at this point:[$scientificName] [$taxonRank]\n");
                    print_r($rec); exit("\n");
                }
            }
        }
    }
    private function get_parent_id_given_taxonID($taxonID)
    {
        if($ancestry = $this->func->get_ancestry_of_taxID($taxonID)) {
            if($parent_id = @$ancestry[1]) return $parent_id; //gets the 2nd record, index 1. The first record index 0 is the taxon in question.
        }
        return false;
    }
    private function get_middle_part($rank)
    {
        if(in_array($rank, array('subgenus', 'subgenera')))     return "subgen.";
        if(in_array($rank, array('section', 'sections')))       return "sect.";
        if(in_array($rank, array('subsection', 'subsections'))) return "subsect.";
        if($rank == 'section botany')       return "sect.";
        if($rank == 'subsection botany')    return "subsect.";
    }
    private function is_one_word($str)
    {
        if(strpos($str, " ") !== false) return false; //not 1 word //string is found
        return true;
    }
    private function format_sciname($str)
    {
        $str = str_replace('“', '"\""', $str);
        $str = str_replace('”', '"\""', $str);
        $str = str_replace('"', '"\""', $str);
        // $str = str_replace("'", "'\''", $str); //better to exclude this bec. of the use of apostrophe: e.g. "Stylosanthes bahiensis 't Mannetje & G.P.Lewis"
        $str = str_replace("`", "'\''", $str);
        $str = str_replace("\n", " ", $str);
        $str = Functions::remove_whitespace($str);
        return $str;
        // echo 'This is how it'\''s done'.
    }
    function run_gnparser($sciname, $type)
    {   // e.g. gnparser -f pretty "Quadrella steyermarkii (Standl.) Iltis &amp; Cornejo"
        $sciname = self::format_sciname($sciname);
        if($sciname = trim($sciname)) {
            $cmd = 'gnparser -f pretty "'.$sciname.'"'; // echo "\n[$cmd]\n";
            if($json = shell_exec($cmd)) { //echo "\n$json\n"; //good debug
                if($obj = json_decode($json)) { //print_r($obj); //exit("\nstop muna\n"); //good debug
                    if(@$obj->canonical) {
                        if($type == 'simple') return $obj->canonical->simple;
                        elseif($type == 'full') return $obj->canonical->full;
                        else exit("\nUndefined type to return from gnparser output. Will exit.\n");    
                    }
                }
            }    
        }
    }
    function lookup_canonical_name($sciname, $type)
    {
        $obj = self::call_gnparser_service($sciname);
        if(!$obj) return;
        // print_r($obj); exit;
        /*Array(
        [0] => stdClass Object(
                [parsed] => 1
                [quality] => 1
                [verbatim] => Agaricales
                [normalized] => Agaricales
                [canonical] => stdClass Object(
                        [stemmed] => Agaricales
                        [simple] => Agaricales
                        [full] => Agaricales
                    )
                [cardinality] => 1
                [id] => e7410ae0-31ac-584b-a362-12cccbd99527
                [parserVersion] => v1.7.1
            )
        )*/
        if(!$type) exit("\nUndefined gnparser-call type. Will exit.\n");
        $obj = $obj[0];
        if($obj->parsed) {
            if($type == 'simple') return $obj->canonical->simple;
            elseif($type == 'full') return $obj->canonical->full;
        }
    }
    private function call_gnparser_service($sciname)
    {
        $sciname = str_replace(" ", "+", $sciname);
        $sciname = str_replace("&", "%26", $sciname);
        $url = $this->service['GNParser'].$sciname;
        $options = $this->download_options;
        $options['expire_seconds'] = false;
        $options['resource_id'] = 'gnparser';
        if($json = Functions::lookup_with_cache($url, $options)) {
            // echo "\ncache is available...\n";
            $obj = json_decode($json); // print_r($obj); //exit;
            return $obj;
        }
        else {
            // echo "\ncache is NOT available...\n";
        }
    }
    private function get_field_from_uri($uri)
    {
        $field = pathinfo($uri, PATHINFO_BASENAME);
        $parts = explode("#", $field);
        if($parts[0]) $field = $parts[0];
        if(@$parts[1]) $field = $parts[1];
        return $field;
    }
    public function resubmit_gnparser_if_applicable($sciname, $taxonRank) //#3 from https://github.com/EOL/ContentImport/issues/33#issuecomment-4598508858
    {   //"Rhopalodiaceae (Karsten) Topachevs'kyj & Oksiyuk, 1960"
        if($taxonRank == 'subgenus') return;
        if(!self::gnparser_type_full_has_subgen($sciname)) return;
        if($inside_parenthesis = self::get_string_inside_parenthesis($sciname)) {
            $sciname2 = str_ireplace("($inside_parenthesis)", "", $sciname);
            $sciname2 = Functions::remove_whitespace($sciname2);
            if($canonical = self::run_gnparser($sciname2, 'full')) return $canonical;
        }
        else return;
    }
    private function gnparser_type_full_has_subgen($sciname)
    {
        if($canonical = self::run_gnparser($sciname, 'full')) {
            if(stripos($canonical, "subgen.") !== false) return true; //string is found
        }
        return false;
    }
    private function get_string_inside_parenthesis($string)
    {
        $pattern = '/\((.*?)\)/';
        if(preg_match($pattern, $string, $matches)) return $matches[1];
    }
    /* copied template
    private function get_taxonID_EOLid_list()
    {
        $tmp_file = Functions::save_remote_file_to_local($this->paths[$this->resource_id], $this->download_options);
        $i = 0;
        foreach(new FileIterator($tmp_file) as $line_number => $line) {
            $i++; if(($i % 1000) == 0) echo "\n".number_format($i)." ";
            // if($i == 1) $line = strtolower($line);
            $row = explode("\t", $line); // print_r($row);
            if($i == 1) {
                $fields = $row;
                $fields = array_filter($fields); //print_r($fields);
                $tmp_fields = $fields;
                continue;
            }
            else {
                if(!@$row[0]) continue;
                $k = 0; $rec = array();
                foreach($fields as $fld) { $rec[$fld] = @$row[$k]; $k++; }
            }
            $rec = array_map('trim', $rec);
            // print_r($rec); exit("\nstopx\n");
            if($val = @$rec['EOLid']) $this->taxonID_EOLid_info[$rec['taxonID']] = $val;
        }
        unlink($tmp_file);
    }
    */
}
?>