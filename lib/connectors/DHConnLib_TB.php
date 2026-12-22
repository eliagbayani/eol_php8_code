<?php
namespace php_active_record;
/* This is now using the latest: TraitBank Reference Hierarchy Version 0.9 (https://doi.org/10.5281/zenodo.22776209)

These ff. workspaces work together:
- generate_higherClassification_8.code-workspace
- DHConnLib_8.code-workspace -- old
- DHConnLib_8v2.code-workspace -- new
- GNParserAPI_8.code-workspace
- DwCA_MatchTaxa2DH.code-workspace
- UseEOLidInTaxon.code-workspace
- GenerateCSV_4Neo4j.code-workspace
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class DHConnLib_TB
{
    // (Dec 22, 2026) the TraitBank Reference Hierarchy file match_taxa_2DH reads, under CONTENT_RESOURCE_LOCAL_PATH. Also used by
    // ZenodoTraitBankAPI::compare_local_DH_to_zenodo() (generate_csv_new_model.php "task": "compare_local_DH_to_zenodo"), to say if it is Zenodo's latest.
    const DH_FILE = 'from_Zenodo/TraitBank_Reference_Hierarchy/tbHierarchyV092.tsv';
    function __construct($folder = false, $path_to_taxa_file = false) //implement: path_to_taxa_file
    {   //$folder is false if global functions here are called elsewhere.
        if($this->resource_id = $folder) {
            $this->path_to_archive_directory = CONTENT_RESOURCE_LOCAL_PATH . '/' . $folder . '_working/';
            $this->archive_builder = new \eol_schema\ContentArchiveBuilder(array('directory_path' => $this->path_to_archive_directory));
        }
        $this->taxon_ids = array();
        $this->debug = array();
        $cache_path = CACHE_PATH . 'active_DH_cache/';
        if(!is_dir($cache_path)) mkdir($cache_path);

        $this->download_options = array(
            'cache_path'         => $cache_path,
            'download_wait_time' => 250000,
            'timeout' => 600,
            'download_attempts' => 1,
            'delay_in_minutes' => 0,
            'expire_seconds' => false
        );
        /* obsolete DH
        $this->main_path = "/Volumes/Crucial_4TB/d_w_h/EOL Dynamic Hierarchy Active Version/dh226/taxon.tsv"; //latest from Katja 17Jul2025
        $this->main_path = CONTENT_RESOURCE_LOCAL_PATH . "/dh226/taxon.tsv"; //exactly same file as above; for K8s */
        // $this->main_path = CONTENT_RESOURCE_LOCAL_PATH . "/from_Zenodo/TraitBank_Reference_Hierarchy/tbHierarchyV091.tsv";
        $this->main_path = CONTENT_RESOURCE_LOCAL_PATH . "/" . self::DH_FILE; // from_Zenodo/TraitBank_Reference_Hierarchy/tbHierarchyV092.tsv

        if ($val = $path_to_taxa_file) $this->main_path = $val;
        echo "\npath_to_taxa_file: [$this->main_path]\n";

        if (!is_dir($this->download_options['cache_path'])) mkdir($this->download_options['cache_path']);
        $this->download_options['expire_seconds'] = 60 * 60 * 24 * 7; //1 week cache

        // /* Not for TraitBank process
        $this->listOf_taxa['order']  = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_order_4maps.txt';
        $this->listOf_taxa['family'] = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_family_4maps.txt';
        $this->listOf_taxa['genus']  = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_genus_4maps.txt';
        $this->listOf_taxa['all']    = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_all_4maps.txt';
        $this->listOf_taxa['all_plantae']    = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_all_plantae_4maps.txt'; //new 23Mar2025
        $this->listOf_taxa['all_chordata']    = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_all_chordata_4maps.txt'; //new 23Mar2025
        $this->listOf_taxa['all_arthropoda']    = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_all_arthropoda_4maps.txt'; //new 23Mar2025
        $this->listOf_taxa['all_passeriformes']    = CONTENT_RESOURCE_LOCAL_PATH . '/listOf_all_passeriformes_4maps.txt'; //new 23Mar2025
        // */

        $this->all_ranks_['order'] = array('infraorder', 'hyporder', 'superorder', 'order', 'suborder');
        $this->all_ranks_['family'] = array('superfamily', 'family', 'subfamily', 'tribe');
        $this->all_ranks_['genus'] = array('genus', 'subgenus', 'series');
        $this->all_ranks_['species'] = array('species', 'subspecies', 'infraspecies', 'species group', 'variety', 'subvariety', 'form');
        $this->all_ranks_['all'] = array_merge($this->all_ranks_['order'], $this->all_ranks_['family'], $this->all_ranks_['genus'], $this->all_ranks_['species']);
        $this->all_ranks_['all_plantae'] = $this->all_ranks_['all'];
        $this->all_ranks_['all_chordata'] = $this->all_ranks_['all'];
        $this->all_ranks_['all_arthropoda'] = $this->all_ranks_['all'];
        $this->all_ranks_['all_passeriformes'] = $this->all_ranks_['all'];

        $this->listOf_taxa['html']  = CONTENT_RESOURCE_LOCAL_PATH . '/listOfTaxa.html';

        /*Array(
        Hi Jen, looking at the actual values for taxon rank in DH.
        I will include these:
        I will exclude these:
            [clade] => 
            [domain] => 
            [phylum] => 
            [subclass] => 
            [class] => 
            [] => 
            [subphylum] => 
            [kingdom] => 
            [infraclass] => 
            [superclass] => 
            [informal group] => 
            [paraphyletic group] => 
        Please confirm. Thanks.
        )*/
        // ---------------- this point start of taxa matching:

    }
    // -------------------------------------------- START taxa matching
    function build_up_taxa_info()
    {
        self::get_taxID_nodes_info($this->main_path, 'taxa_info_4name_matching'); //generates $this->DHCanonical_info
        /*
        $arr = @$this->debug['breakdown'];
        // Functions::start_print_debug($arr, 'elix');
        foreach($arr as $key => $value) {
            if($value > 1) echo "\n[$key][$value]";
        }
        */
        print_r(@$this->debug['status']); echo(" - taxonomicStatus info\n"); //stats only

        // print_r($this->DHCanonical_info['Edwardsiella']);
        // print_r($this->DHCanonical_info['Morganella']);
        // print_r($this->DHCanonical_info['Proteus']);

        echo "\naaa1:".count($this->DHCanonical_info)."";
        echo "\nxxx1:".count($this->DH)."";
        echo "\nyyy1:".count($this->DH_synonyms)."";
        echo "\nzzz1:".count($this->DH_acceptedNames)."\n";
        // exit("\nstopx 173\n");

        // foreach($this->DHCanonical_info as $name => $reks) { SYNONYMS DON'T HAVE EOLid AND higherClassification
        //     foreach($reks as $taxonID => $rek) {
        //         if(substr($rek['t'],0,3) == 'SYN') {
        //             $t = $rek['t'];
        //             $e = $rek['e'];
        //             $c = $rek['c'];
        //             $h = $rek['h'];
        //             if($e || $h) echo "\n[$t]-[$c]-[$e]-[$h]";
        //         }
        //     }
        // }
        // exit("\nelix\n");
        // print_r(@$this->debug['taxonRank']); exit; //stats only
    }
    // -------------------------------------------- END taxa matching
    // ----------------------------------------------------------------- start -----------------------------------------------------------------
    function initialize_get_ancestry_func()
    {
        self::get_taxID_nodes_info($this->main_path, 'initialize');
        self::get_taxID_nodes_info($this->main_path, 'buildup ancestry and children');

        /* just debug
        echo "\n mint2EOLid: ".count($this->mint2EOLid)."\n";
        echo "\n taxID_info: ".count($this->taxID_info)."\n";
        */
            
        /* tests only - OK
        $eol_id = '46564414'; //Gadus
        if($ancestry = self::get_ancestry_of_taxID($eol_id)) print_r($ancestry); //worked OK
        else echo "\nNo ancestry\n";
        if($children_json = self::get_children_from_json_cache($eol_id, array(), true)) {
            $children = json_decode($children_json);
            echo "\n---- children start";
            print_r($children); //worked OK
            echo "\n---- children end";
        }
        else echo "\nNo children\n";
        echo "\ncount: ".count($this->taxID_info)."\n";
        echo("\n-end tests-\n");
        */
    }
    function generate_any_taxa_list($what)
    {
        if ($what == 'kingdom Plantae') self::get_taxID_nodes_info($this->main_path, 'list of taxa plantae', 'all_plantae'); // for all Plantae taxa
        if ($what == 'phylum Chordata') self::get_taxID_nodes_info($this->main_path, 'list of taxa chordata', 'all_chordata'); // for all x taxa
        if ($what == 'phylum Arthropoda') self::get_taxID_nodes_info($this->main_path, 'list of taxa arthropoda', 'all_arthropoda'); // for all x taxa
        if ($what == 'phylum Passeriformes') self::get_taxID_nodes_info($this->main_path, 'list of taxa passeriformes', 'all_passeriformes'); // for all x taxa
    }
    function generate_children_of_taxa_from_DH() /* This generates cache of children of order, family & genus. Also generates respective list txt files. */
    {
        self::get_taxID_nodes_info($this->main_path, 'list of taxa', 'all'); //for original generation of map data - all taxa with EOLid
        self::get_taxID_nodes_info($this->main_path, 'initialize');
        self::get_taxID_nodes_info($this->main_path, 'buildup ancestry and children');

        self::get_taxID_nodes_info($this->main_path, 'save children of genus and family', 'order');
        self::get_taxID_nodes_info($this->main_path, 'save children of genus and family', 'family');
        self::get_taxID_nodes_info($this->main_path, 'save children of genus and family', 'genus');

        /* tests only - OK
        $eol_id = '46564414'; //Gadus
        // $ancestry = self::get_ancestry_of_taxID($eol_id); print_r($ancestry); //worked OK
        $children = self::get_children_from_json_cache($eol_id, array(), true); print_r($children); //worked OK
        echo "\ncount: ".count($this->taxID_info)."\n";
        exit("\n-end tests-\n");
        */
        exit("\nend muna\n");
    }
    public function list_all_taxa_in_html()
    {
        self::get_taxID_nodes_info($this->main_path, 'list of taxa in html', 'all'); //for original generation of map data - all taxa with EOLid
    }
    public function get_taxID_nodes_info($txtfile, $purpose, $filter_rank = '', $returnYN = false)
    {
        if (!$txtfile) $txtfile = $this->main_path; //default value
        echo "\nPurpose: $purpose...\n";
        if ($purpose == 'initialize') $this->mint2EOLid = array();
        elseif ($purpose == 'buildup ancestry and children') {
            $this->taxID_info = array();
            $this->descendants = array();
        }

        // /* for GBIF map data
        if (in_array($purpose, array(
            'list of taxa',
            'list of taxa plantae',
            'list of taxa chordata',
            'list of taxa arthropoda',
            'list of taxa passeriformes',
            'save children of genus and family'
        ))) {
            $FILE = Functions::file_open($this->listOf_taxa[$filter_rank], 'w'); //this file will be used DATA-1818
            fwrite($FILE, implode("\t", array('canonicalName', 'EOLid', 'taxonRank', 'taxonomicStatus')) . "\n");
        }
        // */

        // /*
        if($purpose == 'list of taxa in html') {
            $FILE = Functions::file_open($this->listOf_taxa['html'], 'w');
        }

        // */

        $i = 0;
        $found = 0;
        foreach (new FileIterator($txtfile) as $line_number => $line) {
            $i++;
            if (($i % 500000) == 0) echo "\n" . number_format($i) . " ";
            // if($i == 1) $line = strtolower($line);
            $row = explode("\t", $line); // print_r($row);
            if ($i == 1) {
                $fields = $row;
                $fields = array_filter($fields); //print_r($fields);
                continue;
            } else {
                if (!@$row[0]) continue;
                $k = 0;
                $rec = array();
                foreach ($fields as $fld) {
                    $rec[$fld] = @$row[$k];
                    $k++;
                }
            }
            $rec = Functions::shorten_record($rec); //important for TB use
            $rec = array_map('trim', $rec);
            // print_r($rec); exit("\nstopx\n");
            /*Array( old DH
                [taxonID] => EOL-000000285725
                [source] => COL:9aaa4a27dfd2a6bedfb6f58f737de541
                [furtherInformationURL] => http://www.catalogueoflife.org/col/details/species/id/9aaa4a27dfd2a6bedfb6f58f737de541
                [acceptedNameUsageID] => 
                [parentNameUsageID] => EOL-000000285680
                [scientificName] => Mandevilla foliosa (Müll. Arg.) Hemsl.
                [higherClassification] => Life|Cellular|Eukaryota|Archaeplastida|Chloroplastida|Streptophyta|Embryophytes|Tracheophyta|Spermatophytes|Angiosperms|Eudicots|Superasterids|Asterids|Gentianales|Apocynaceae|Mandevilla
                [taxonRank] => species
                [taxonomicStatus] => accepted
                [canonicalName] => Mandevilla foliosa
                ----- These 5 gone in DH for TB -----
                [taxonRemarks] => 
                [datasetID] => COL-141
                [EOLid] => 6847986
                [EOLidAnnotations] => 
                [Landmark] => 
            )*/
            /* new DH for TB
            Array(
                [taxonID] => 7920
                [acceptedNameUsageID] => 
                [parentNameUsageID] => 
                [scientificName] => Archaea Woese et al., 2024
                [canonicalName] => Archaea
                [scientificNameAuthorship] => Woese et al., 2024
                [taxonRank] => domain
                [taxonomicStatus] => accepted
                [source] => https://www.catalogueoflife.org/data/taxon/CRLT8
                [higherClassification] => 
            ) */

            /* old 
            if ($EOLid = @$rec['eolID']) {} //latest DH version: 
            elseif ($EOLid = @$rec['taxonID']) {} //for any taxon extension
            else exit("\nERROR: Taxon extension error 2026.\n");
            */
            // /* new: DHConnLib for TB does not have eolID anymore
            if ($EOLid = $rec['taxonID']) {} //latest DH version: 
            else exit("\nERROR: Taxon extension error 2026.\n");
            // */


            if ($purpose == 'taxa_info_4name_matching') { //print_r($rec); exit("\nstopy\n");
                /*Array(
                    [taxonID] => EOL-000000000001
                    [acceptedNameUsageID] => 
                    [parentNameUsageID] => 
                    [scientificName] => Life
                    [canonicalName] => Life
                    [scientificNameAuthorship] => 
                    [taxonRank] => 
                    [taxonomicStatus] => accepted
                    [datasetID] => patch2.2.6
                    [source] => patch2.2.6:000000000001
                    [furtherInformationURL] => https://doi.org/10.5281/zenodo.15398562
                    [eolID] => 2913056
                    [Landmark] => 3
                    [higherClassification] => 
                )*/
                $taxonID = $rec['taxonID'];
                $taxonomicStatus = $rec['taxonomicStatus'];
                $taxonRank = $rec['taxonRank'];             //stats only
                @$this->debug['taxonRank'][$taxonRank]++;   //stats only

                @$this->debug['status'][$taxonomicStatus]++;
                if ($canonicalName = $rec['canonicalName']) {
                    // if($taxonomicStatus == 'accepted') {
                        $rec['eolID'] = $taxonID; //new
                        $this->DHCanonical_info[$canonicalName][$taxonID] = array('r' => $rec['taxonRank'], 'e' => $rec['eolID'], 'h' => $rec['higherClassification']
                            , 'u' => $rec['acceptedNameUsageID']
                            , 'c' => $rec['canonicalName'] //canonicalName will be used for Katja's #2 - #4 & #5 here: https://github.com/EOL/ContentImport/issues/33#issue-3234665155
                            , 't' => $rec['taxonID']       //canonicalName will be used for Katja's #2 - #4 & #5 here: https://github.com/EOL/ContentImport/issues/33#issue-3234665155
                            , 's' => substr($rec['taxonomicStatus'],0,1)); // 'a' accepted | 'n' not accepted
                        @$this->debug['breakdown'][$canonicalName]++;
                    // }
                }
                
                // /* ========== generate_synonyms_info
                // SYN-000000207590	EOL-000000462763		Cassia pendula E.Agbayani	Senna pendula	E.Agbayani	variety	not accepted	COL-15	COL:a423c550b4fd0b0feefa2477637935ff	http://www.catalogueoflife.org/annual-checklist/2019/details/species/id/19f057e06cfc7dbd915c90b6bb2e5f70/synonym/a423c550b4fd0b0feefa2477637935ff			
                $acceptedNameUsageID = $rec['acceptedNameUsageID'];
                $taxonRank = $rec['taxonRank'];
                
                // $this->DH[$taxonID] = array("c" => $canonicalName, "r" => $taxonRank, "t" => $taxonID); //get all records, should be no filter here
                $this->DH[$taxonID] = array("c" => $canonicalName, "r" => $taxonRank); //get all records, should be no filter here

                if($acceptedNameUsageID) {
                    $this->DH_acceptedNames[$acceptedNameUsageID][$taxonID] = '';
                }
                
                // if(substr($taxonID,0,3) == 'SYN') $this->DH_synonyms[$taxonID] = $acceptedNameUsageID;   //old DH
                if($rec['taxonomicStatus'] == 'not accepted') $this->DH_synonyms[$taxonID] = $acceptedNameUsageID;      //new DH for TB
                // ========== */
            }

            if ($purpose == 'initialize') $this->mint2EOLid[$rec['taxonID']] = $EOLid;
            elseif ($purpose == 'buildup ancestry and children') {
                if ($parent_id = @$this->mint2EOLid[$rec['parentNameUsageID']]) {
                    $this->taxID_info[$EOLid] = array("pID" => $parent_id, 'r' => @$rec['taxonRank'], 'n' => $rec['scientificName']); //used for ancesty and more
                    $this->descendants[$parent_id][$EOLid] = ''; //used for descendants (children)
                } else { // nothing to be done here. nature of the beast. Since not all EOL-000000000000 has an EOLid.
                    // print_r($rec);
                    // echo "\nInvestigate: this parentNameUsageID [".$rec['parentNameUsageID']."] [$parent_id] doesn't have an EOLid \n";
                }
            } elseif ($purpose == 'save children of genus and family') {
                // if($rec['taxonRank'] == $filter_rank)
                if (in_array($rec['taxonRank'], $this->all_ranks_[$filter_rank])) {
                    if ($eol_id = $EOLid) {
                        $found++;
                        $json = self::get_children_from_json_cache($eol_id);
                        // $children = json_decode($json, true); // print_r($children); //debug only

                        // /* text file here will be used in generating map data for taxa with descendants/children (DATA-1818)
                        if ($val = $rec['canonicalName']) $sciname = $val;
                        else                             $sciname = Functions::canonical_form($rec['scientificName']);
                        $save = array($sciname, $eol_id, $rec['taxonRank'], $rec['taxonomicStatus']);
                        fwrite($FILE, implode("\t", $save) . "\n");
                        // */

                        // if($found >= 5) break; //debug only
                    }
                }
            } elseif ($purpose == 'list of taxa') { //for GBIF map data
                if (in_array($rec['taxonRank'], $this->all_ranks_['all'])) {
                    if ($eol_id = $EOLid) {
                        $found++;
                        // /* text file here will be used in generating map data for all taxa
                        if ($val = $rec['canonicalName']) $sciname = $val;
                        else                             $sciname = Functions::canonical_form($rec['scientificName']);
                        $save = array($sciname, $eol_id, $rec['taxonRank'], $rec['taxonomicStatus']);
                        fwrite($FILE, implode("\t", $save) . "\n");
                        // */
                        // if($found >= 5) break; //debug only
                        // $debug[$rec['taxonRank']] = '';
                        $taxID_rank_info[$EOLid] = array('r' => $rec['taxonRank'], 'n' => $rec['scientificName']); //to use in GBIF maps
                    }
                }
            } elseif ($purpose == 'list of taxa plantae') { //2025 - //for GBIF map data
                if (self::rec_is_Plantae_YN($rec)) $found = self::proceed_save_or_not($rec, $found, $FILE);
            } elseif ($purpose == 'list of taxa chordata') { //2025 - //for GBIF map data
                if (self::rec_is_Chordata_YN($rec)) $found = self::proceed_save_or_not($rec, $found, $FILE);
            } elseif ($purpose == 'list of taxa arthropoda') { //2025 - //for GBIF map data
                if (self::rec_is_Arthropoda_YN($rec)) $found = self::proceed_save_or_not($rec, $found, $FILE);
            } elseif ($purpose == 'list of taxa passeriformes') { //2025 - //for GBIF map data
                if (self::rec_is_Passeriformes_YN($rec)) $found = self::proceed_save_or_not($rec, $found, $FILE);
            }


            elseif ($purpose == 'list of taxa in html') {
                $rec['eolID'] = $rec['taxonID']; //new
                if($eol_id = @$rec['eolID']) {
                    if($rec['taxonomicStatus'] == 'accepted') { $found++;
                        $url = "https://www.eol.org/pages/$eol_id";
                        $sciname = $rec['scientificName'];
                        $html = "<a href='$url'>$sciname ($eol_id)</a><br>";
                        fwrite($FILE, $html . "\n");
                        // if($found >= 5) break; //debug only
                    }
                }
            }
        } //end foreach()
        if (in_array($purpose, array(
            'list of taxa',
            'list of taxa plantae',
            'list of taxa chordata',
            'list of taxa arthropoda',
            'list of taxa passeriformes',
            'save children of genus and family'
        ))) fclose($FILE);
        // print_r($debug);

        if ($returnYN && $purpose == 'list of taxa') {
            return $taxID_rank_info; //to be used in library GBIFoccurrenceAPI_DwCA - save_ids_to_text_from_many_folders()
        }
    }
    private function proceed_save_or_not($rec, $found, $FILE)
    {
        $rec['eolID'] = $rec['taxonID']; //new
        if ($EOLid = @$rec['eolID']) {}         //latest DH version: 
        elseif ($EOLid = @$rec['taxonID']) {}   //for any taxon extension
        else exit("\nTaxon extension errorl.\n");

        // if(in_array($rec['taxonRank'], $this->all_ranks_['all'])) { //this block was copied above; from $purpose == 'list of taxa'
        if ($eol_id = $EOLid) {
            $found++;
            // /* text file here will be used in generating map data for all Plantae taxa
            if ($val = $rec['canonicalName']) $sciname = $val;
            else                             $sciname = Functions::canonical_form($rec['scientificName']);
            $save = array($sciname, $eol_id, $rec['taxonRank'], $rec['taxonomicStatus']);
            fwrite($FILE, implode("\t", $save) . "\n");
            // */
        }
        // }
        return $found;
    }
    private function rec_is_Plantae_YN($rec)
    {
        if ($higherClassification = $rec['higherClassification']) {
            /* if(stripos($higherClassification, "Plantae") !== false) return true;    //string is found --- did not work */
            // Phylums list based from: https://www.gbif.org/species/6
            if ((stripos($higherClassification, "Anthocerotophyta") !== false)   ||    //string is found
                (stripos($higherClassification, "Bryophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Charophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Chlorophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Glaucophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Langiophytophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Marchantiophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Rhodophyta") !== false) ||     //string is found
                (stripos($higherClassification, "Tracheophyta") !== false)     //string is found
            ) return true;
        }
        return false;
    }
    private function rec_is_Chordata_YN($rec)
    {
        if ($higherClassification = $rec['higherClassification']) {
            if (stripos($higherClassification, "Chordata") !== false) return true;    //string is found
        }
        return false;
    }
    private function rec_is_Arthropoda_YN($rec)
    {
        if ($higherClassification = $rec['higherClassification']) {
            if (stripos($higherClassification, "Arthropoda") !== false) return true;    //string is found
        }
        return false;
    }
    private function rec_is_Passeriformes_YN($rec)
    {
        if ($higherClassification = $rec['higherClassification']) {
            if (stripos($higherClassification, "Passeriformes") !== false) return true;    //string is found
        }
        return false;
    }

    function get_children_from_json_cache($name, $options = array(), $gen_descendants_ifNot_availableYN = true)
    {
        // download_wait_time
        if (!isset($options['expire_seconds'])) $options['expire_seconds'] = false;
        if (!isset($options['cache_path'])) $options['cache_path'] = $this->download_options['cache_path'];
        $md5 = md5($name);
        $cache1 = substr($md5, 0, 2);
        $cache2 = substr($md5, 2, 2);
        if (!file_exists($options['cache_path'] . $cache1)) mkdir($options['cache_path'] . $cache1);
        if (!file_exists($options['cache_path'] . "$cache1/$cache2")) mkdir($options['cache_path'] . "$cache1/$cache2");
        $cache_path = $options['cache_path'] . "$cache1/$cache2/$name" . "_ch" . ".json";
        if (file_exists($cache_path)) {
            // echo "\nRetrieving cache ($name)...\n"; //good debug
            $file_contents = file_get_contents($cache_path);
            $cache_is_valid = true;
            if (($file_contents && $cache_is_valid) || (strval($file_contents) == "0" && $cache_is_valid)) {
                $file_age_in_seconds = time() - filemtime($cache_path);
                if ($file_age_in_seconds < $options['expire_seconds']) return $file_contents;
                if ($options['expire_seconds'] === false) return $file_contents;
            }
            @unlink($cache_path);
        } else {  //almost not seen, since all concerned taxa will have a json file. Even for those without children will have '[]' json value
            // echo "\nAlert: json not yet saved for this taxon ($name).\n"; exit("\n-=-=-=\n");
        }
        if ($gen_descendants_ifNot_availableYN) {
            //generate json
            // echo "\nGenerating cache json for the first time ($name)...\n"; //good debug
            $children = self::get_descendants_of_taxID($name); // echo "\nchildren: "; print_r($children);
            $json = json_encode($children);
            if ($json) {
                if ($FILE = Functions::file_open($cache_path, 'w')) {
                    fwrite($FILE, $json);
                    fclose($FILE);
                }
            }
            return $json;
        }
    }
    function get_descendants_of_taxID($uid, $direct_descendants_only_YN = false, $this_descendants = array())
    {
        if (!isset($this->descendants)) $this->descendants = $this_descendants;
        $final = array();
        $descendants = array();
        if ($val = @$this->descendants[$uid]) $descendants = array_keys($val);
        if ($direct_descendants_only_YN) return $descendants;
        if ($descendants) {
            foreach ($descendants as $child) {
                $final[$child] = '';
                if ($val = @$this->descendants[$child]) {
                    $descendants2 = array_keys($val);
                    foreach ($descendants2 as $child2) {
                        $final[$child2] = '';
                        if ($val = @$this->descendants[$child2]) {
                            $descendants3 = array_keys($val);
                            foreach ($descendants3 as $child3) {
                                $final[$child3] = '';
                                if ($val = @$this->descendants[$child3]) {
                                    $descendants4 = array_keys($val);
                                    foreach ($descendants4 as $child4) {
                                        $final[$child4] = '';
                                        if ($val = @$this->descendants[$child4]) {
                                            $descendants5 = array_keys($val);
                                            foreach ($descendants5 as $child5) {
                                                $final[$child5] = '';
                                                if ($val = @$this->descendants[$child5]) {
                                                    $descendants6 = array_keys($val);
                                                    foreach ($descendants6 as $child6) {
                                                        $final[$child6] = '';
                                                        if ($val = @$this->descendants[$child6]) {
                                                            $descendants7 = array_keys($val);
                                                            foreach ($descendants7 as $child7) {
                                                                $final[$child7] = '';
                                                                if ($val = @$this->descendants[$child7]) {
                                                                    $descendants8 = array_keys($val);
                                                                    foreach ($descendants8 as $child8) {
                                                                        $final[$child8] = '';
                                                                        if ($val = @$this->descendants[$child8]) {
                                                                            $descendants9 = array_keys($val);
                                                                            foreach ($descendants9 as $child9) {
                                                                                $final[$child9] = '';
                                                                                if ($val = @$this->descendants[$child9]) {
                                                                                    $descendants10 = array_keys($val);
                                                                                    foreach ($descendants10 as $child10) {
                                                                                        $final[$child10] = '';
                                                                                        if ($val = @$this->descendants[$child10]) {
                                                                                            $descendants11 = array_keys($val);
                                                                                            foreach ($descendants11 as $child11) {
                                                                                                $final[$child11] = '';
                                                                                                if ($val = @$this->descendants[$child11]) {
                                                                                                    $descendants12 = array_keys($val);
                                                                                                    foreach ($descendants12 as $child12) {
                                                                                                        $final[$child12] = '';
                                                                                                        if ($val = @$this->descendants[$child12]) {
                                                                                                            $descendants13 = array_keys($val);
                                                                                                            foreach ($descendants13 as $child13) {
                                                                                                                $final[$child13] = '';
                                                                                                                if ($val = @$this->descendants[$child13]) {
                                                                                                                    $descendants14 = array_keys($val);
                                                                                                                    foreach ($descendants14 as $child14) {
                                                                                                                        $final[$child14] = '';
                                                                                                                        if ($val = @$this->descendants[$child14]) {
                                                                                                                            $descendants15 = array_keys($val);
                                                                                                                            foreach ($descendants15 as $child15) {
                                                                                                                                $final[$child15] = '';
                                                                                                                                if ($val = @$this->descendants[$child15]) {
                                                                                                                                    $descendants16 = array_keys($val);
                                                                                                                                    foreach ($descendants16 as $child16) {
                                                                                                                                        $final[$child16] = '';
                                                                                                                                        if ($val = @$this->descendants[$child16]) {
                                                                                                                                            $descendants17 = array_keys($val);
                                                                                                                                            foreach ($descendants17 as $child17) {
                                                                                                                                                $final[$child17] = '';

                                                                                                                                                if ($val = @$this->descendants[$child17]) {
                                                                                                                                                    $descendants18 = array_keys($val);
                                                                                                                                                    foreach ($descendants18 as $child18) {
                                                                                                                                                        $final[$child18] = '';
                                                                                                                                                        if ($val = @$this->descendants[$child18]) {
                                                                                                                                                            $descendants19 = array_keys($val);
                                                                                                                                                            foreach ($descendants19 as $child19) {
                                                                                                                                                                $final[$child19] = '';
                                                                                                                                                                if ($val = @$this->descendants[$child19]) {
                                                                                                                                                                    $descendants20 = array_keys($val);
                                                                                                                                                                    foreach ($descendants20 as $child20) {
                                                                                                                                                                        $final[$child20] = '';
                                                                                                                                                                        if ($val = @$this->descendants[$child20]) {
                                                                                                                                                                            $descendants21 = array_keys($val);
                                                                                                                                                                            foreach ($descendants21 as $child21) {
                                                                                                                                                                                $final[$child21] = '';
                                                                                                                                                                                if ($val = @$this->descendants[$child21]) {
                                                                                                                                                                                    $descendants22 = array_keys($val);
                                                                                                                                                                                    foreach ($descendants22 as $child22) {
                                                                                                                                                                                        $final[$child22] = '';
                                                                                                                                                                                        if ($val = @$this->descendants[$child22]) {
                                                                                                                                                                                            $descendants23 = array_keys($val);
                                                                                                                                                                                            foreach ($descendants23 as $child23) {
                                                                                                                                                                                                $final[$child23] = '';
                                                                                                                                                                                                if ($val = @$this->descendants[$child23]) {
                                                                                                                                                                                                    $descendants24 = array_keys($val);
                                                                                                                                                                                                    foreach ($descendants24 as $child24) {
                                                                                                                                                                                                        $final[$child24] = '';
                                                                                                                                                                                                        if ($val = @$this->descendants[$child24]) {
                                                                                                                                                                                                            $descendants25 = array_keys($val);
                                                                                                                                                                                                            foreach ($descendants25 as $child25) {
                                                                                                                                                                                                                $final[$child25] = '';
                                                                                                                                                                                                                if ($val = @$this->descendants[$child25]) {
                                                                                                                                                                                                                    $descendants26 = array_keys($val);
                                                                                                                                                                                                                    foreach ($descendants26 as $child26) {
                                                                                                                                                                                                                        $final[$child26] = '';
                                                                                                                                                                                                                        if ($val = @$this->descendants[$child26]) {
                                                                                                                                                                                                                            $descendants27 = array_keys($val);
                                                                                                                                                                                                                            foreach ($descendants27 as $child27) {
                                                                                                                                                                                                                                $final[$child27] = '';
                                                                                                                                                                                                                                if ($val = @$this->descendants[$child27]) {
                                                                                                                                                                                                                                    $descendants28 = array_keys($val);
                                                                                                                                                                                                                                    foreach ($descendants28 as $child28) {
                                                                                                                                                                                                                                        $final[$child28] = '';
                                                                                                                                                                                                                                        if ($val = @$this->descendants[$child28]) {
                                                                                                                                                                                                                                            $descendants29 = array_keys($val);
                                                                                                                                                                                                                                            foreach ($descendants29 as $child29) {
                                                                                                                                                                                                                                                $final[$child29] = '';
                                                                                                                                                                                                                                                if ($val = @$this->descendants[$child29]) {
                                                                                                                                                                                                                                                    $descendants30 = array_keys($val);
                                                                                                                                                                                                                                                    foreach ($descendants30 as $child30) {
                                                                                                                                                                                                                                                        $final[$child30] = '';
                                                                                                                                                                                                                                                        exit("\nReached level 30, will need to extend.\n");
                                                                                                                                                                                                                                                    }
                                                                                                                                                                                                                                                }
                                                                                                                                                                                                                                            }
                                                                                                                                                                                                                                        }
                                                                                                                                                                                                                                    }
                                                                                                                                                                                                                                }
                                                                                                                                                                                                                            }
                                                                                                                                                                                                                        }
                                                                                                                                                                                                                    }
                                                                                                                                                                                                                }
                                                                                                                                                                                                            }
                                                                                                                                                                                                        }
                                                                                                                                                                                                    }
                                                                                                                                                                                                }
                                                                                                                                                                                            }
                                                                                                                                                                                        }
                                                                                                                                                                                    }
                                                                                                                                                                                }
                                                                                                                                                                            }
                                                                                                                                                                        }
                                                                                                                                                                    }
                                                                                                                                                                }
                                                                                                                                                            }
                                                                                                                                                        }
                                                                                                                                                    }
                                                                                                                                                }
                                                                                                                                            }
                                                                                                                                        }
                                                                                                                                    }
                                                                                                                                }
                                                                                                                            }
                                                                                                                        }
                                                                                                                    }
                                                                                                                }
                                                                                                            }
                                                                                                        }
                                                                                                    }
                                                                                                }
                                                                                            }
                                                                                        }
                                                                                    }
                                                                                }
                                                                            }
                                                                        }
                                                                    }
                                                                }
                                                            }
                                                        }
                                                    }
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        if ($final) {
            $final = array_keys($final);
            $final = array_filter($final); //remove null arrays
            $final = array_unique($final); //make unique --- not actually needed here, but just put it anyway.
            $final = array_values($final); //reindex key
            return $final;
        }
        return array();
    }
    function get_ancestry_of_taxID($tax_id)
    {
        $final = array();
        if (!$tax_id) return $final;
        $final[] = $tax_id;
        while ($parent_id = @$this->taxID_info[$tax_id]['pID']) {

            // /* this block is for Katie's image bundles where we're getting 10 images per family: DATA-1861
            if (@$this->taxID_info[$tax_id]['r'] == 'family') $this->families[$this->taxID_info[$tax_id]['n']] = '';
            // $this->families is named as $func2->families in Eol_v3_API.php
            // */

            if (!in_array($parent_id, $final)) $final[] = $parent_id;
            else {
                if ($parent_id == 1) return $final;
                else {
                    print_r($final);
                    exit("\nInvestigate $parent_id already in array.\n");
                }
            }
            $tax_id = $parent_id;
        }
        return $final;
    }
    function grab_from_DH($task, $EOLids) //works OK, once used but not atm.
    {
        $txtfile = $this->main_path; //default value
        echo "\nTask: $task...\n";
        $ret = array();
        $i = 0;
        foreach (new FileIterator($txtfile) as $line_number => $line) {
            $i++;
            if (($i % 500000) == 0) echo "\n" . number_format($i) . " ";
            $row = explode("\t", $line); // print_r($row);
            if ($i == 1) {
                $fields = $row;
                $fields = array_filter($fields); //print_r($fields);
                continue;
            } else {
                if (!@$row[0]) continue;
                $k = 0;
                $rec = array();
                foreach ($fields as $fld) {
                    $rec[$fld] = @$row[$k];
                    $k++;
                }
            }
            $rec = array_map('trim', $rec); // print_r($rec); exit("\nstopx\n");
            /*Array(
                [taxonID] => EOL-000000000001
                [acceptedNameUsageID] => 
                [parentNameUsageID] => 
                [scientificName] => Life
                [canonicalName] => Life
                [scientificNameAuthorship] => 
                [taxonRank] => 
                [taxonomicStatus] => accepted
                [datasetID] => patch2.2.6
                [source] => patch2.2.6:000000000001
                [furtherInformationURL] => https://doi.org/10.5281/zenodo.15398562
                [eolID] => 2913056
                [Landmark] => 3
                [higherClassification] => 
            )*/
            if($task == 'get_DH_info_forEOLids') {
                $rec['eolID'] = $rec['taxonID']; //new
                if($eolID = $rec['eolID']) { //DH rec has eolID
                    if(isset($EOLids[$eolID])) $ret[$eolID] = array('r' => $rec['taxonRank'], 'c' => $rec['canonicalName']);
                }
            }
        } //end foreach()
        return $ret;
    }
    function prepare_ParentEdge($param)
    {   //step 1
        $p['task'] = 'build_taxonID_EOLid_info';
        self::do_things_from_DH($p);
        //step 2
        self::do_things_from_DH($param); //task here is = 'generate_ParentEdge_csv'
    }
    function do_things_from_DH($param)
    {
        $task = $param['task'];
        // ---------- start customize part ----------
        if(in_array($task, array('generate_PageNode_csv', 'generate_ParentEdge_csv'))) {
            $fhandle = $param['fhandle'];
            /* obsolete
            require_library('connectors/GenerateCSV_4EOLNeo4j');
            $func = new GenerateCSV_4EOLNeo4j(array('resource_id' => 'wala lang'));
            */
            require_library('connectors/GenerateCSVnm_4EOLNeo4j');
            $func = new GenerateCSVnm_4EOLNeo4j(array('resource_id' => 'wala lang'));
        }
        // ---------- end customize part ----------
        $txtfile = $this->main_path; //default value
        echo "\nTask: $task...[$txtfile]\n";
        $ret = array();
        $i = 0;

        // /* customize specific tasks here:
        if($task == 'generate_PageNode_csv') {
            $unique_ids = array();                    
        }
        // end customize */

        foreach (new FileIterator($txtfile) as $line_number => $line) {
            $i++;
            if (($i % 500000) == 0) echo "\n" . number_format($i) . " ";
            $row = explode("\t", $line); // print_r($row);
            if ($i == 1) {
                $fields = $row;
                $fields = array_filter($fields); //print_r($fields);
                continue;
            } else {
                if (!@$row[0]) continue;
                $k = 0;
                $rec = array();
                foreach ($fields as $fld) {
                    $fld = $this->small_field($fld);
                    $rec[$fld] = @$row[$k];
                    $k++;
                }
            }
            $rec = array_map('trim', $rec); //print_r($rec); exit("\nstopx\n");
            /*Array( /resources//from_Zenodo/TraitBank_Reference_Hierarchy/tbHierarchyV091.tsv
                [taxonID] => 7920
                [acceptedNameUsageID] => 
                [parentNameUsageID] => 
                [scientificName] => Archaea Woese et al., 2024
                [canonicalName] => Archaea
                [scientificNameAuthorship] => Woese et al., 2024
                [taxonRank] => domain
                [taxonomicStatus] => accepted
                [source] => https://www.catalogueoflife.org/data/taxon/CRLT8
                [higherClassification] => 
            )*/
            $rec['eolID'] = $rec['taxonID']; //new
            if($task == 'generate_PageNode_csv') {
                /*  nodes/Page.csv
                    page_id:ID(Page-ID),canonical,rank,status,:LABEL
                    01,Gadus morhua,species,page
                    02,Chanos chanos,species,page
                    100,Gadus,genus,page
                    101,Chanos,genus,page

                    //new tb data model - Eli removed scientificNameID as it it questionable?
                    fwrite($WRITE, "taxonID:ID(Taxon-ID){id-type:long},scientificName,rank,status,:LABEL"."\n"); //new tb data model
                */
                // if($rec['taxonomicStatus'] == 'accepted') {
                    $rec['eolID'] = $rec['taxonID']; //new
                    if($eolID = $rec['eolID']) { //e.g. 2913056
                        if(is_numeric($eolID)) {
                            if(!isset($unique_ids[$eolID])) {
                                $unique_ids[$eolID] = '';
                                // $fieldz = array('eolID', 'canonicalName', 'taxonRank', 'taxonomicStatus'); //old
                                $fieldz = array('taxonID', 'scientificName', 'taxonRank', 'taxonomicStatus'); //new tb data model
                                $csv = $func->format_csv_entry($rec, $fieldz);
                                $csv .= 'Page'; //Labels are preferred to be singular nouns
                                // $csv .= 'Taxon'; //Labels are preferred to be singular nouns
                                fwrite($fhandle, $csv."\n");                
                            }
                        }
                    }
                // }
            }
            elseif($task == 'build_taxonID_EOLid_info') {
                $rec['eolID'] = $rec['taxonID']; //new
                if($eolID = $rec['eolID']) {
                    if(is_numeric($eolID)) {
                        $taxonID = $rec['taxonID'];
                        $this->taxonID_EOLid_info[$taxonID] = $eolID;
                    }
                }
            }
            elseif($task == 'generate_ParentEdge_csv') {
                $taxonID = $rec['taxonID'];
                $parentNameUsageID = $rec['parentNameUsageID'];
                if($new_taxonID = @$this->taxonID_EOLid_info[$taxonID]) {
                    if($new_parentNameUsageID = @$this->taxonID_EOLid_info[$parentNameUsageID]) {
                        if(is_numeric($new_taxonID) && is_numeric($new_parentNameUsageID)) {
                            $rek = array();
                            $rek['taxonID'] = $new_taxonID;
                            $rek['parentNameUsageID'] = $new_parentNameUsageID;
                            /*  edges/parent.csv
                                page_id:START_ID(Page-ID),page_id:END_ID(Page-ID),:TYPE
                                gadus_m,gadus,parent
                                chanos_c,chanos,parent */
                            $fieldz = array('taxonID', 'parentNameUsageID');
                            $csv = $func->format_csv_entry($rek, $fieldz);
                            $csv .= 'PARENT'; //Type are preferred to be singular nouns
                            fwrite($fhandle, $csv."\n");
                        }
                    }
                }
            }
        }
    }
    private function small_field($uri)
    {
        // $uri = str_replace("TaxonID", "taxonID", $uri);          //copied template
        // $uri = str_replace("tb:taxonKey", "taxonKey", $uri);     //copied template
        return pathinfo($uri, PATHINFO_FILENAME);
    }
    /*========================================================================================Ends here. Below here is remnants from a copied template */
    /*
    private function write2txt_unclassified_parents()
    {
        $WRITE = fopen($this->main_path.'/taxonomy1.txt', "a");
        foreach($this->unclassified_parent as $sci => $rec) {
            // print_r($rec); exit;
            $rek = array();
            $rek[] = $rec['uid'];
            $rek[] = $rec['pID'];
            $rek[] = $rec['n'];
            $rek[] = ''; //$rec['r']; -- no longer 'no rank'
            $rek[] = '';
            $rek[] = '';
            fwrite($WRITE, implode("\t|\t", $rek)."\t|\t"."\n");
        }
        fclose($WRITE);
        unset($this->unclassified_parent);
    }
    */
}
