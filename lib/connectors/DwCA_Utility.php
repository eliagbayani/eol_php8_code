<?php
namespace php_active_record;
/* connector: [dwca_utility.php]
Processes any DwCA archive file.
Using the parentNameUsageID, generates a new DwCA with a new taxon column: http://rs.tdwg.org/dwc/terms/higherClassification
User Warning: Undefined property `rights` on eol_schema\Taxon as defined by `http://rs.tdwg.org/dwc/xsd/tdwg_dwcterms.xsd` in /opt/homebrew/var/www/eol_php_code/vendor/eol_content_schema_v2/DarwinCoreExtensionBase.php on line 168
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class DwCA_Utility
{
    // (Dec 2, 2026) for params['resource'] 'add_canonical_Katja' (run_gnparser_dwca.php) these are written by DwCA_RunGNParser, not carried over here
    const GNPARSER_OWN_ROWTYPES = array("http://eol.org/schema/reference/reference", "http://rs.gbif.org/terms/1.0/reference", "http://eol.org/schema/media/document");
    // (Dec 31, 2026) task 'gen_hC_using_pID_and_ancestry': the rank order of higherClassification, from Katja (ContentImport #54, comment 8230870319).
    // Used to place the kingdom..genus column names that aren't on a taxon's parentNameUsageID chain. See get_higherClassification_merged().
    const HC_RANK_SEQUENCE = array('kingdom', 'subkingdom', 'infrakingdom', 'division', 'phylum', 'subphylum', 'subdivision', 'infraphylum', 'parvphylum',
        'megaclass', 'superclass', 'class', 'subclass', 'infraclass', 'subterclass', 'superorder', 'order', 'suborder', 'infraorder', 'parvorder',
        'superfamily', 'epifamily', 'family', 'subfamily', 'supertribe', 'tribe', 'subtribe', 'infratribe', 'genus', 'subgenus', 'species',
        'infraspecific name', 'subspecies', 'variety', 'form', 'subvariety', 'subform');
    const HC_COLUMN_RANKS = array('aK' => 'kingdom', 'aP' => 'phylum', 'aC' => 'class', 'aO' => 'order', 'aF' => 'family', 'aG' => 'genus'); // the ancestry columns (shortened)
    const HC_ROOT_NAMES_LEFT_OUT = array('Biota'); // only as a chain's top (no parent): WoRMS's root, whose taxonRank is 'kingdom'; Brazilian Flora's genus Biota Endl. stays
    function __construct($folder = NULL, $dwca_file = NULL, $params = array())
    {
        if($folder) {
            $this->resource_id = $folder;
            $this->path_to_archive_directory = CONTENT_RESOURCE_LOCAL_PATH . '/' . $folder . '_working/';
            $this->archive_builder = new \eol_schema\ContentArchiveBuilder(array("directory_path" => $this->path_to_archive_directory));
        }
        $this->params = $params; //print_r($params); exit;
        $this->dwca_file = $dwca_file;
        /* un-comment if it will cause probs to other connectors
        $this->download_options = array("download_wait_time" => 2000000, 'timeout' => 1200, 'download_attempts' => 2, 'delay_in_minutes' => 1, 'resource_id' => 26);
        $this->download_options["expire_seconds"] = false; //debug - false means it will use cache
        */
        $this->debug = array();
        
        /* Please take note of some Meta XML entries have upper and lower case differences */
        $this->extensions = array("http://rs.gbif.org/terms/1.0/vernacularname"     => "vernacular",
                                  "http://rs.tdwg.org/dwc/terms/occurrence"         => "occurrence",
                                  "http://rs.tdwg.org/dwc/terms/measurementorfact"  => "measurementorfact",
                                  "http://rs.tdwg.org/dwc/terms/taxon"              => "taxon",
                                  "http://eol.org/schema/media/document"            => "document",
                                  "http://rs.gbif.org/terms/1.0/reference"          => "reference",
                                  "http://eol.org/schema/agent/agent"               => "agent",

                                  //start of other row_types: check for NOTICES or WARNINGS, add here those undefined URIs
                                  "http://rs.gbif.org/terms/1.0/description"        => "document",
                                  "http://rs.gbif.org/terms/1.0/multimedia"         => "document",
                                  "http://eol.org/schema/reference/reference"       => "reference",
                                  "http://eol.org/schema/association"               => "association",
                                  // encountered 22Sep2026 from: https://zenodo.org/records/13316357 (Smith et al, 2011)
                                  "http://rs.tdwg.org/dwc/terms/event"              => "event"
                                  );

                                  /*
                                  [1] => http://rs.gbif.org/terms/1.0/speciesprofile
                                  [6] => http://rs.gbif.org/terms/1.0/typesandspecimen
                                  [7] => http://rs.gbif.org/terms/1.0/distribution
                                  "http://eol.org/schema/association"               => "association"  --> unsuccessful, ContentArchiveBuilder.php has to be updated.
                                  */
    
        if(@$this->resource_id == 24) {
            $this->taxon_ids = array();
        }
        
        $this->public_domains = array("http://creativecommons.org/licenses/publicdomain/", "https://creativecommons.org/share-your-work/public-domain/", "https://creativecommons.org/share-your-work/public-domain/cc0/");
        $this->shorten_fields = false; //used in computing higherClassification
        $temp = CONTENT_RESOURCE_LOCAL_PATH . 'neo4j_debug'; 
        if(!is_dir($temp)) {
            echo "\nAttempt (2) to mkdir() [$temp]\n";
            mkdir($temp);
        } 
        $this->neo4j_debug_folder = $temp;
    }

    private function start($dwca_file = false, $download_options = array("timeout" => 172800, 'expire_seconds' => 60*60*24*1)) //probably default expires in 1 day 60*60*24*1. Not false.
    {
        if($dwca_file) $this->dwca_file = $dwca_file; //used by /conncectors/lifedesk_eol_export.php
        
        // /* un-comment in real operation
        require_library('connectors/INBioAPI');
        $func = new INBioAPI();
        $paths = $func->extract_archive_file($this->dwca_file, "meta.xml", $download_options); //true 'expire_seconds' means it will re-download, will NOT use cache. Set TRUE when developing
        // print_r($paths); exit("\n-exit muna-\n");
        // */

        /* development only
        $paths = Array(
            'archive_path' => '/Volumes/T5_Black_SSD/eol_php_code_tmp/dir_63956_globi/',
                'temp_dir' => '/Volumes/T5_Black_SSD/eol_php_code_tmp/dir_63956_globi/'
        );
        */

        if(!$paths) {
            echo "\nERROR: DwCA not found [$this->dwca_file]\n";
            if(is_dir($this->path_to_archive_directory)) recursive_rmdir($this->path_to_archive_directory);
            return false;
        }
        
        $this->archive_path = $paths['archive_path'];
        $temp_dir = $paths['temp_dir'];
        $harvester = new ContentArchiveReader(NULL, $this->archive_path);
        $tables = $harvester->tables;
        $index = array_keys($tables);
        if(!($tables["http://rs.tdwg.org/dwc/terms/taxon"][0]->fields)) { // take note the index key is all lower case
            debug("Invalid archive file. Program will terminate.");
            return false;
        }
        return array("harvester" => $harvester, "temp_dir" => $temp_dir, "tables" => $tables, "index" => $index);
    }    
    function convert_archive($preferred_rowtypes = false, $excluded_rowtypes = false) //same as convert_archive_by_adding_higherClassification(); just doesn't generate higherClassification
    {   /* param $preferred_rowtypes is the option to include-only those row_types you want on your final DwCA. 1st client was DATA-1770 */
        require_library('connectors/RemoveHTMLTagsAPI');
        echo "\nConverting archive to EOL DwCA...\n";
        //placeholder for customized resources with respective download_options
        
        // /* from Smithsonian Contribution to ???
        if(stripos($this->resource_id, "SCtZ-") !== false)      $annotateYes = true;
        elseif(stripos($this->resource_id, "scb-") !== false)   $annotateYes = true;
        elseif(stripos($this->resource_id, "scz-") !== false)   $annotateYes = true;
        else                                                    $annotateYes = false;
        // */
        
        if(Functions::is_production()) echo "\nProduction running...\n";
        else                           echo "\nLocal running...\n";
        
        if(in_array($this->resource_id, array("170_final", "BF", "cites_taxa", "727"))) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 60*60*24*30)); //1 month expire
        elseif(in_array($this->resource_id, array("wikimedia_comnames", "71_new", "368_removed_aves", "itis_2019-08-28", "itis_2020-07-28", 
            "itis_2020-12-01", "itis_2022-02-28_all_nodes", "368_final"))) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
        elseif(in_array($this->resource_id, array("wiki_en_report"))) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
        elseif(in_array($this->resource_id, array("globi_associations", "globi_associations_final", "final_SC_unitedstates"))) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
        elseif(in_array($this->resource_id, array("xxx")))                                $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 60*60*24*1)); //expires 1 day
        elseif(in_array($this->resource_id, array("gbif_classification", "gbif_classification_without_ancestry", "gbif_classification_final", 
                                                  "26", "368_removed_aves", "617_ENV", "wikipedia_en_traits_FTG", "wikipedia_en_traits_tmp1", "wikipedia_en_traits_tmp2", "wikipedia_en_traits", 
                                                  "wikipedia_en_traits_tmp4", "21_ENV_03", 
                                                  "10088_5097_ENV", "10088_6943_ENV", 
                                                  "118935_ENV", "120081_ENV", "120082_ENV", "118986_ENV", "118920_ENV", "120083_ENV", "118237_ENV",
                                    "MoftheAES_ENV", "30355_ENV", "27822_ENV", "30354_ENV", "119035_ENV", "118946_ENV", "118936_ENV", "118950_ENV", 
                                    "120602_ENV", "119187_ENV", "118978_ENV", "118941_ENV", "119520_ENV", "119188_ENV",
                                    "15423_ENV", "91155_ENV")) || @$this->params['resource'] == 'all_BHL') {
            if(Functions::is_production()) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
            else                           $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 60*60*1)); //1 hour expire
        }
        elseif(@$this->params['resource'] == "fillup_missing_parents_GBIFChecklists") $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
        elseif(substr($this->resource_id,0,3) == 'SC_' || substr($this->resource_id,0,2) == 'c_') $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 60*60*24*1)); //1 day expire
        elseif(stripos($this->resource_id, "_meta_recoded") !== false) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //0 orig expires now | during dev false
        elseif($annotateYes) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
        else {
            // $info = self::start(); //default doesn't expire. Your call. -- orig row
            if(Functions::is_production()) $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //expires now
            else                           $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0)); //60*60*1 - 1 hour expire
        }

        if(!$info) return false;

        $temp_dir = $info['temp_dir'];
        $harvester = $info['harvester'];
        $tables = $info['tables'];
        $index = $info['index'];
        /* e.g. $index -> these are the row_types
        Array
            [0] => http://rs.tdwg.org/dwc/terms/taxon
            [1] => http://rs.gbif.org/terms/1.0/vernacularname
            [2] => http://rs.tdwg.org/dwc/terms/occurrence
            [3] => http://rs.tdwg.org/dwc/terms/measurementorfact
        */
        // print_r($index); exit; //good debug to see the all-lower case URIs
        echo "\nParams passed: "; print_r(@$this->params);
        foreach($index as $row_type) {

            /* ----------customized start------------ */
            /* used already - obsolete
            if(substr($this->resource_id,0,3) == 'SC_') {
                if($this->resource_id == 'SC_australia') {}
                else break; //all extensions will be processed elsewhere. Bec. meta.xml does not reflect actual extension details. DwCA seems hand-created.
            }
            */
            // if(stripos($this->resource_id, "_fxMoFchild") !== false) break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == 'wikipedia_en_traits_tmp4') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '26_MoF_normalized') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '26_delta') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '26_delta_new') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if(stripos($this->resource_id, "_cleaned_MoF_habitat") !== false) break; //all extensions will be processed elsewhere. debug only, during dev only //string is found
            // if($this->resource_id == 'inat_images_3Mcap') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == 'inat_images_100cap') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '368_cleaned_MoF') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->params['resource'] == "Deltas_4hashing") break; //all extensions will be processed elsewhere. debug only
            // if(in_array($this->resource_id, array('parent_BV_consolid8', 'TS_consolid8'))) break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == 'globi_associations') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if(stripos($this->resource_id, "_meta_recoded") !== false) break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '26_ENV_2') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '26_ENV_3') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '26_ENV_final') break; //all extensions will be processed elsewhere. debug only, during dev only
            // if($this->resource_id == '20_ENV_final') break; //all extensions will be processed elsewhere. debug only, during dev only
            
            /* not used
            if($this->resource_id == 'globi_associations_refuted') break; //all extensions will be processed elsewhere IN real operation.
            */

            if(@$this->params['resource'] == "fillup_missing_parents_GBIFChecklists") break; //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "neo4j_prep") break;                            //all extensions will be processed elsewhere.

            // /* all extensions will be processed here except for these 3: MoF Associations and Occurrence
            // if(@$this->params['resource'] == "analyze_MoF") break; //all extensions will be processed elsewhere. //debug only; comment in real operation.
            // */

            /* during dev only; comment in real operation ... Remember this
            if(@$this->params['resource'] == "add_canonical_Katja") break;    //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "match_taxa_2DH") break;         //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "use_EOLid_as_taxonID") break;   //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "revise_keyword_map") break;     //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "create_Media_from_MoF") break;  //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "remove_Media_with_criteria") break;  //all extensions will be processed elsewhere.
            if(@$this->params['resource'] == "update_taxa") break;  //all extensions will be processed elsewhere.
            */

            // if(@$this->params['resource'] == "add_canonical_Katja") break;    //all extensions will be processed elsewhere.
            // if(@$this->params['resource'] == "match_taxa_2DH") break;         //all extensions will be processed elsewhere.

            if(@$this->params['resource'] == "generate_TB_files") break;    //all extensions will be processed elsewhere. //this is part of main operation
            if(@$this->params['resource'] == "convert_model_2DwCA") break;  //all extensions will be processed elsewhere. //this is part of main operation


            if(in_array($this->resource_id, array("368_removed_aves", "wiki_en_report"))) break; //all extensions will be processed elsewhere.
            elseif(in_array($this->resource_id, array("BF", "gbif_classification", "gbif_classification_without_ancestry", "gbif_classification_final", 
                                                      "708", "Brazilian_Flora_with_canonical"))) break; //all extensions will be processed elsewhere.
            /* ----------customized end-------------- */
            if($preferred_rowtypes) {
                if(!in_array($row_type, $preferred_rowtypes)) continue;
            }
            if($excluded_rowtypes) { //1st client is environments_2_eol.php -> apply_old_formats_filters()
                if(in_array($row_type, $excluded_rowtypes)) continue;
            }
            // (Dec 2, 2026) run_gnparser_dwca.php: reference.tab and media are written by DwCA_RunGNParser (references used only by media/taxa are removed)
            if(@$this->params['resource'] == "add_canonical_Katja" && in_array($row_type, DwCA_Utility::GNPARSER_OWN_ROWTYPES)) continue;
            if(@$this->extensions[$row_type]) { //process only defined row_types
                // if(@$this->extensions[$row_type] == 'document') continue; //debug only
                echo "\nprocessing...DwCA_Utility...x: [$row_type]: ".@$this->extensions[$row_type]."...\n";
                
                // /* customized
                if((in_array($this->resource_id, array("10088_5097_ENV", "10088_6943_ENV", "118935_ENV", "120081_ENV", "120082_ENV", "118986_ENV", 
                    "118920_ENV", "120083_ENV", 
                    "118237_ENV", "MoftheAES_ENV", "30355_ENV", "27822_ENV", "30354_ENV", "119035_ENV", "118946_ENV", "118936_ENV", "118950_ENV", 
                    "120602_ENV", "119187_ENV", "118978_ENV", "118941_ENV", "119520_ENV", "119188_ENV",
                    "15423_ENV", "91155_ENV")) || @$this->params['resource'] == 'all_BHL') && $row_type == "http://rs.tdwg.org/dwc/terms/occurrence") {
                    // echo "\nGoes here 100\n";
                    self::process_fields($harvester->process_row_type($row_type), 'occurrence_specific');
                }
                elseif($annotateYes && $row_type == "http://rs.tdwg.org/dwc/terms/occurrence") {
                    // echo "\nGoes here 200\n";
                    self::process_fields($harvester->process_row_type($row_type), 'occurrence_specific');
                }
                else { //original, the rest goes here

                    /* Is the right sol'n for insuficient memory. And NOT increasing the memory allocation in wikimedia_subsets.php
                    if($this->resource_id == '71_new' && $row_type == "http://eol.org/schema/media/document") {
                        self::carry_over($meta, 'document'); //was never run but should work just need to get the value for $meta from local $info.
                    }
                    */
                    // echo "\nGoes here 300\n";                                        
                    if(in_array(@$this->params['resource'], array('update_taxa', 'add_canonical_Katja', 'match_taxa_2DH', 'use_EOLid_as_taxonID', 'revise_keyword_map', 'remove_MoF_Occurrence'))) {
                        // echo "\nGoes here 3-100\n";
                        $meta = $tables[$row_type][0];
                        self::carry_over($meta, $this->extensions[$row_type]); //was never run but should work just need to get the value for $meta from local $info.
                    }
                    else { //orig | the rest goes here
                        // echo "\nGoes here 3-200 - [".$this->extensions[$row_type]."]\n";
                        self::process_fields($harvester->process_row_type($row_type), $this->extensions[$row_type]);
                    }
                }
                // */
                
            }
            else echo "\nun-processed:A [$row_type]: ".@$this->extensions[$row_type]."\n";
        } //end foreach()
        
        // /* ================================= start of customization =================================
        if($this->resource_id == "24") {
            require_library('connectors/AntWebDataAPI');
            $func = new AntWebDataAPI($this->taxon_ids, $this->archive_builder, 24);
            $func->start($harvester, 'http://rs.tdwg.org/dwc/terms/taxon');
        }
        if($this->resource_id == 'globi_associations') {
            require_library('connectors/Globi_Refuted_Records');
            require_library('connectors/GloBIDataAPI');
            require_library('connectors/RemoveHTMLTagsAPI');
            $func = new GloBIDataAPI($this->archive_builder, 'globi');
            $func->start($info); //didn't use like above bec. memory can't handle 'occurrence' and 'association' TSV files
        }
        /* not used
        if($this->resource_id == 'globi_associations_refuted') {
            require_library('connectors/GloBIRefutedRecords');
            $func = new GloBIRefutedRecords($this->archive_builder, 'none');
            $func->start($info); //generates report for DATA-1854
        }
        */
        if($this->resource_id == 'globi_associations_final') {
            require_library('connectors/DWCA_Associations_Fix');
            $func = new DWCA_Associations_Fix($this->archive_builder, $this->resource_id);
            $func->start($info);
        }

        // if($this->resource_id == 'globi_associations_tmp1') { //working OK but was changed to below: more maintainable moving forward
        if(@$this->params['resource'] == 'remove_unused_references') { //1st client GloBI
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->remove_unused_references($info, $this->params['resource_name']);
        }
        if(@$this->params['resource'] == 'remove_unused_occurrences') { //1st client GloBI
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->remove_unused_occurrences($info, $this->params['resource_name']);
        }
        if(@$this->params['resource'] == 'remove_MoF_for_taxonID') { //1st client TRY database, 2nd WoRMS.tar.gz
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->remove_MoF_for_taxonID($info, $this->params['resource_name']);
        }
        if(@$this->params['resource'] == 'move_MoF_col_2childMoF') { //1st client TRY database
            require_library('connectors/Move_col_inMoF_2child_inMoF_API');
            $func = new Move_col_inMoF_2child_inMoF_API($this->archive_builder, $this->resource_id);
            $func->start($info, $this->params['resource_name']);
        }
        if(@$this->params['resource'] == 'remove_unused_media') { //1st client micro*scope
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->remove_unused_media($info, $this->params['resource_name']);
        }

        if(in_array($this->resource_id, array('final_SC_unitedstates')) || @$this->params['resource'] == 'MoF_normalized') {
            require_library('connectors/DWCA_Measurements_Fix');
            $func = new DWCA_Measurements_Fix($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(@$this->params['resource'] == 'MoF_reassign_values') {
            require_library('connectors/DWCA_Measurements_ReassignValuesAPI');
            $func = new DWCA_Measurements_ReassignValuesAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(@$this->params['resource'] == 'create_Media_from_MoF') {
            require_library('connectors/DwCA_CreateMediaFromMoF');
            $func = new DwCA_CreateMediaFromMoF($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(@$this->params['resource'] == 'remove_Media_with_criteria') {
            require_library('connectors/DwCA_RemoveMediaWithCriteria');
            $func = new DwCA_RemoveMediaWithCriteria($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(@$this->params['resource'] == 'update_taxa') {
            require_library('connectors/DwCA_UpdateTaxa');
            $func = new DwCA_UpdateTaxa($this->archive_builder, $this->resource_id);
            $func->start($info);
        }

        if(in_array($this->resource_id, array('NorthAmericanFlora_All_subset'))) {
            require_library('connectors/DWCA_Remove_MoF_RecordsAPI');
            $func = new DWCA_Remove_MoF_RecordsAPI($this->archive_builder, $this->resource_id); //diff ways of removing MoF records
            $func->task2_remove_MoF_records_with_criteria($info);
        }

        /* this has been run already. Other connector(s) are created for further adjustments on DwCA's. e.g. DATA-1841
        if(substr($this->resource_id,0,3) == 'SC_') {
            if($this->resource_id == 'SC_australia') { //customized for DATA-1833
                require_library('connectors/SC_Australia2019');
                $func = new SC_Australia2019($this->archive_builder, $this->resource_id);
                $func->start($info);
            }
            else { //regular func called from original task
                require_library('connectors/SpeciesChecklistAPI');
                $func = new SpeciesChecklistAPI($this->archive_builder, $this->resource_id);
                $func->start($info);
            }
        }
        */

        if(@$this->params['resource'] == "fillup_missing_parents_GBIFChecklists") { //this block also processes SC_ DwCA files.
            require_library('connectors/FillUpMissingParents_GBIFChecklistsAPI');
            $func = new FillUpMissingParents_GBIFChecklistsAPI($this->archive_builder, $this->resource_id, $this->archive_path);
            $func->start($info);
        }
        elseif(substr($this->resource_id,0,3) == 'SC_' || substr($this->resource_id,0,2) == 'c_') { //for DATA-1841 terms remapping. "c_" resources (3) came from DATA-1840.
            require_library('connectors/SpeciesChecklistAPI');
            $func = new SpeciesChecklistAPI($this->archive_builder, $this->resource_id);
            $func->start_terms_remap($info, $this->resource_id);
        }
        if($this->resource_id == '727') {
            require_library('connectors/USDAPlants2019');
            $func = new USDAPlants2019($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if($this->resource_id == '26') {
            echo "\nGoes here: [WoRMS_post_process]\n";
            require_library('connectors/WoRMS_post_process');
            $func = new WoRMS_post_process($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if($this->resource_id == '707') {
            require_library('connectors/BirdsADW_Data');
            $func = new BirdsADW_Data($this->archive_builder, $this->resource_id);
            $func->start($info);
        }

        if($this->resource_id == '20_ENV_final') { //1st client of AddTrait2EoLDwCA
            require_library('connectors/AddTrait2EoLDwCA');
            $func = new AddTrait2EoLDwCA($this->archive_builder, $this->resource_id);
            $func->start($info);
        }

        if(in_array($this->resource_id, array("parent_basal_values_Carnivora", "parent_basal_values"))) {
            require_library('connectors/SDRreportLib');
            $func = new SDRreportLib($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if($this->resource_id == '368_removed_aves') {
            require_library('connectors/RemoveAvesChildrenAPI');
            $func = new RemoveAvesChildrenAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("itis_2019-08-28", "itis_2020-07-28", "itis_2020-12-01", "itis_2022-02-28_all_nodes", "368_final"))) { //all resources which undergo SynonymsHandling
            require_library('connectors/SynonymsHandlingAPI');
            $func = new SynonymsHandlingAPI($this->archive_builder, $this->resource_id);
            $func->synonym_updates($info);
        }
        if($this->resource_id == '233') {
            require_library('connectors/MediaConvertAPI');
            $func = new MediaConvertAPI($this->archive_builder, $this->resource_id);
            $func->start_233($info);
        }
        if($this->resource_id == '170_final') { //resource with .mp4 files
            require_library('connectors/MovieFilesAPI');
            $func = new MovieFilesAPI($this->archive_builder, $this->resource_id);
            $func->update_dwca($info);
        }
        if($this->resource_id == 'BF') {
            require_library('connectors/BrazilianFloraAPI');
            $func = new BrazilianFloraAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if($this->resource_id == 'gbif_classification') {
            require_library('connectors/GBIF_classificationAPI_v2');
            $func = new GBIF_classificationAPI_v2($this->resource_id, $this->archive_builder);
            $func->fix_remaining_conflicts($info);
        }
        if($this->resource_id == 'gbif_classification_without_ancestry') {
            require_library('connectors/GBIF_classificationAPI_v2');
            $func = new GBIF_classificationAPI_v2($this->resource_id, $this->archive_builder);
            $func->create_dwca_without_ancestry($info);
        }
        if($this->resource_id == 'gbif_classification_final') {
            require_library('connectors/RemoveSurrogatesGBIF');
            $func = new RemoveSurrogatesGBIF($this->resource_id, $this->archive_builder);
            $func->remove_surrogates_from_GBIF($info);
        }
        
        // if(stripos($this->resource_id, "SCtZ-") !== false)      $annotateYes = true;
        // elseif(stripos($this->resource_id, "scb-") !== false)  $annotateYes = true;
        // elseif(stripos($this->resource_id, "scz-") !== false)  $annotateYes = true;
        // else                                                    $annotateYes = false;
        
        /* === Edit for new resources === */
        if(in_array($this->resource_id, array("21_ENV", "617_ENV", "26_ENV", "10088_5097_ENV", "10088_6943_ENV", "118935_ENV", "120081_ENV", 
            "120082_ENV", "118986_ENV", "118920_ENV", "120083_ENV", 
            "118237_ENV", "MoftheAES_ENV", "30355_ENV", "27822_ENV", "30354_ENV", "119035_ENV", "118946_ENV", "118936_ENV", "118950_ENV", 
            "120602_ENV", "119187_ENV", "118978_ENV", "118941_ENV", "119520_ENV", "119188_ENV",
            "15423_ENV", "91155_ENV", "20_ENV")) || $annotateYes || in_array(@$this->params['resource'], array('all_BHL', 'Pensoft_journals')))
        { //first 2 clients: Amphibiaweb, Wikipedia EN. Then all_BHL and Pensoft_journals...
            echo "\nGoes here really: [$this->resource_id]\n";
            require_library('connectors/ContributorsMapAPI');
            require_library('connectors/Environments2EOLmain'); //previously Environments2EOLfinal
            $func = new Environments2EOLmain($this->archive_builder, $this->resource_id, $this->params);
            $func->start($info);
        }
        /*
        if(in_array($this->resource_id, array("21_ENVO", "617_ENVO"))) { exit("\nOBSOLETE: Vangelis path\n");
            require_library('connectors/EnvironmentsFilters');
            $func = new EnvironmentsFilters($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        */
        if($this->resource_id == '26_ENV_2') {
            require_library('connectors/Remove_MoF_WithoutTaxa');
            $func = new Remove_MoF_WithoutTaxa($this->resource_id, $this->archive_builder);
            $func->start($info);
        }
        if($this->resource_id == '26_ENV_3') {
            require_library('connectors/Remove_MoF_WithoutTaxaReal');
            $func = new Remove_MoF_WithoutTaxaReal($this->resource_id, $this->archive_builder);
            $func->start($info);
        }
        if($this->resource_id == '26_ENV_final') {
            require_library('connectors/Change_measurementIDs');
            $func = new Change_measurementIDs($this->resource_id, $this->archive_builder);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("eBirdClementsV69"))) {
            require_library('connectors/Add_measurementIDs');
            $func = new Add_measurementIDs($this->resource_id, $this->archive_builder);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("FAOFisheryStat"))) {
            require_library('connectors/MakeUnique_measurementIDs');
            $func = new MakeUnique_measurementIDs($this->resource_id, $this->archive_builder);
            $func->start($info);
        }

        if(in_array($this->resource_id, array("Polytraits"))) {
            require_library('connectors/ContributorsMapAPI');
            require_library('connectors/PolytraitsAPI');
            $func = new PolytraitsAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }

        if(in_array($this->resource_id, array("708", "21_final", "617_final"))) {
            require_library('connectors/New_EnvironmentsEOLDataConnector');
            $func = new New_EnvironmentsEOLDataConnector($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        
        // /* remove all records for taxon with habitat value(s) that are descendants of both marine and terrestrial
        if((stripos($this->resource_id, "_cleaned_MoF_habitat") !== false) ||                //string is found
           (in_array($this->resource_id, array('wikipedia_en_traits_tmp3', 'TreatmentBank_ENV_01', '21_ENV_01', '26_delta_new', 'AntWeb_ENV_3')))
          ) {
            require_library('connectors/Clean_MoF_Habitat_API');
            $func = new Clean_MoF_Habitat_API($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        // */
        
        // /* Exclusively for TreatmentBank, Amphibiaweb, WoRMS etc with same ancestry structure e.g. kingdom, phylum, class, order, family.
        if(in_array($this->resource_id, array('TreatmentBank_adjustment_02', '21_ENV_02', '26_MoF_normalized_2', 'AntWeb_ENV_2'))) {
            require_library('connectors/CladeSpecificFilters4Habitats_API');
            $func = new CladeSpecificFilters4Habitats_API($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(in_array($this->resource_id, array('TreatmentBank_adjustment_03'))) {
            require_library('connectors/GeorgiaCntry_vs_StateAPI');
            $func = new GeorgiaCntry_vs_StateAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        // */
        
        // /* ====================== parts of a whole: will run one after the other ======================
        if(in_array($this->resource_id, array("wikipedia_en_traits_FTG"))) { //This is exclusively for Wikipedia Interred traits resource only.
            require_library('connectors/FilterTermGroupByTaxa');
            $func = new FilterTermGroupByTaxa($this->archive_builder, $this->resource_id, $this->params);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("wikipedia_en_traits_tmp1", "wikipedia_en_traits_tmp4", "21_ENV_03"))) { //calls a generic utility
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->remove_taxa_without_MoF($info);
        }
        // if(in_array($this->resource_id, array("wikipedia_en_traits"))) {     //old
        if(in_array($this->resource_id, array("wikipedia_en_traits_tmp2"))) {        //new
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->remove_contradicting_traits_fromMoF($info);
        }
        // ====================== end: parts of a whole ====================== */
        
        if(in_array($this->resource_id, array("WoRMS2EoL_zip"))) { //calls a generic utility
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->gen_canonical_list_from_taxa($info);
            $func->add_canonical_in_taxa($info);
        }
        if(@$this->params['resource'] == "add_canonical_4_neo4j") {
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->gen_canonical_list_from_taxa($info);
            $func->add_canonical_in_taxa($info);
        }

        if($this->resource_id == 'wiki_en_report') { //just a report, not creating a resource
            require_library('connectors/ResourceUtility');
            $func = new ResourceUtility($this->archive_builder, $this->resource_id);
            $func->report_4_Wikipedia_EN_traits($info);
            exit("\n-stop munax-\n");
        }
        if(in_array($this->resource_id, array("368_merged_MoF"))) {
            require_library('connectors/MergeMoFrecordsAPI');
            $func = new MergeMoFrecordsAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("368_cleaned_MoF"))) {
            require_library('connectors/Remove_MoF_recordsAPI');
            $func = new Remove_MoF_recordsAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(stripos($this->resource_id, "_meta_recoded") !== false) {
            require_library('connectors/MetaRecodingAPI');
            $func = new MetaRecodingAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(stripos($this->resource_id, "_fxMoFchild") !== false) {
            require_library('connectors/FixMoFChildRecordsAPI');
            $func = new FixMoFChildRecordsAPI($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        
        if(in_array($this->resource_id, array("parent_BV_consolid8", "TS_consolid8", "parent_TS_consolid8"))) {
            require_library('connectors/SDR_Consolid8API');
            $func = new SDR_Consolid8API($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if($this->resource_id == "wikidata-hierarchy-final" || @$this->params['resource'] == "fillup_missing_parents") {
            require_library('connectors/FillUpMissingParentsAPI');
            $func = new FillUpMissingParentsAPI($this->archive_builder, $this->resource_id, $this->archive_path);
            $func->start($info);
            /* for testing
            $sciname = "Sarracenia flava 'Maxima'";
            //$sciname = "Adenanthos cuneatus ‘Flat Out’";
            $sciname = "Gadus morhua Linneaus 1972";
            // $canonical = $func->add_cannocial_using_gnparser($sciname, 'series');
            $canonical = $func->add_cannocial_using_gnparser($sciname, 'genus');
            exit("\n[$sciname] [$canonical]\n");
            */
        }

        if(@$this->params['resource'] == "Deltas_4hashing") {
            require_library('connectors/DeltasHashIDsAPI');
            $func = new DeltasHashIDsAPI($this->archive_builder, $this->resource_id, $this->archive_path);
            $func->start($info);
        }
        if(@$this->params['resource'] == "neo4j_prep") {
            require_library('connectors/DwCA_Parse_Taxa_and_MoF_API');
            $func = new DwCA_Parse_Taxa_and_MoF_API($this->archive_builder, $this->resource_id, $this->archive_path);
            $func->start($info);
        }

        if(in_array($this->resource_id, array('inat_images_100cap', 'inat_images_3Mcap', 'inat_images_3Mcap_2', 'inat_images_3Mcap_3'))) {
            require_library('connectors/iNatImagesSelectAPI');
            $func = new iNatImagesSelectAPI($this->archive_builder, $this->resource_id, $this->archive_path, $this->params);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("wikidata_hierarchy"))) { //1st client is: wikidata_hierarchy
            require_library('connectors/DwCA_AssignEOLidAPI');
            $func = new DwCA_AssignEOLidAPI($this->archive_builder, $this->resource_id, $this->archive_path);
            $func->start($info);
        }
        // /* -------------------- Preparing DwCA for Neo4j ingestion:
        if(in_array($this->resource_id, array("Brazilian_Flora_with_canonical")) || @$this->params['resource'] == "add_canonical_Katja") { //1st client is: Brazilian_Flora_with_canonical
            require_library('connectors/DwCA_RunGNParser');
            $func = new DwCA_RunGNParser($this->archive_builder, $this->resource_id, $this->archive_path, $this->params);
            $func->start($info);
        }
        if(@$this->params['resource'] == "match_taxa_2DH") {
            require_library('connectors/DwCA_MatchTaxa2DH_Functions');
            require_library('connectors/DwCA_MatchTaxa2DH');
            $func = new DwCA_MatchTaxa2DH($this->archive_builder, $this->resource_id, $this->archive_path, $this->params);
            $func->start($info);
        }
        if(@$this->params['resource'] == "use_EOLid_as_taxonID") {
            require_library('connectors/DwCA_UseEOLidInTaxa');
            $func = new DwCA_UseEOLidInTaxa($this->archive_builder, $this->resource_id, $this->archive_path, $this->params);
            $func->start($info);
        }
        // -------------------- */
        if(@$this->params['resource'] == "analyze_MoF") {
            require_library('connectors/AnalyzeMoF_API');
            $func = new AnalyzeMoF_API($this->archive_builder, $this->resource_id, $this->archive_path, (array) @$this->params['frs_options'], (array) @$this->params['analyze_options']); // options for its Full Reference Search (Nov 25, 2026); supplied_name, discarded_rowtypes (Nov 27, 2026)
            $func->start($info);
        }

        if(@$this->params['resource'] == "generate_TB_files") {
            require_library('connectors/ZenodoTraitBankAPI');
            require_library('connectors/GenerateTB_Files_Functions');
            require_library('connectors/GenerateTB_FilesAPI');
            $func = new GenerateTB_FilesAPI($this->archive_builder, $this->resource_id, $this->archive_path, $this->params);
            $func->start($info);
        }

        if(@$this->params['resource'] == "revise_keyword_map") {
            require_library('connectors/DwCA_ReviseKeywordMap');
            $func = new DwCA_ReviseKeywordMap($this->archive_builder, $this->resource_id, $this->archive_path);
            $func->start($info);
        }

        if(in_array($this->resource_id, array("TreatmentBank_adjustment_01"))) { //calls a generic utility
            require_library('connectors/DwCA_Rem_Taxa_Adjust_MoF_API');
            $func = new DwCA_Rem_Taxa_Adjust_MoF_API($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        if(in_array($this->resource_id, array("Brazilian_Flora"))) { //calls a generic utility
            require_library('connectors/Mov_TaxaRef_2MOF_API');
            $func = new Mov_TaxaRef_2MOF_API($this->archive_builder, $this->resource_id);
            $func->start($info);
        }
        
        // ================================= end of customization ================================= */ 
        
        $this->archive_builder->finalize(TRUE);
        // /* un-comment in real operation -- remove temp dir
        recursive_rmdir($temp_dir);
        echo ("\n temporary directory removed: " . $temp_dir);
        // */
        Functions::start_print_debug($this->debug, $this->resource_id."_DwCA_Util", $this->neo4j_debug_folder, array("Dataset: {$this->resource_id}")); // (Dec 10, 2026) always written, starting with when this run was
        return true;
    }
    function convert_archive_files($lifedesks) //used by: connectors/lifedesk_eol_export.php
    {
        require_library('connectors/RemoveHTMLTagsAPI');
        foreach($lifedesks as $ld) //e.g. $ld = "LD_afrotropicalbirds" or "LD_afrotropicalbirds_multimedia"
        {
            $dwca_file = CONTENT_RESOURCE_LOCAL_PATH.$ld.".tar.gz";
            // $dwca_file = WEB_ROOT."/applications/content_server/resources/".$ld.".tar.gz";
            echo "\nConverting multiple DwCA files [$ld] into one final DwCA...\n";
            $info = self::start($dwca_file);
            $temp_dir = $info['temp_dir'];
            $harvester = $info['harvester'];
            $tables = $info['tables'];
            $index = $info['index'];
            /*
            Array
                [0] => http://rs.tdwg.org/dwc/terms/taxon
                [1] => http://rs.gbif.org/terms/1.0/vernacularname
                [2] => http://rs.tdwg.org/dwc/terms/occurrence
                [3] => http://rs.tdwg.org/dwc/terms/measurementorfact
            */
            foreach($index as $row_type) {
                if(@$this->extensions[$row_type]) { //process only defined row_types
                    // if(@$this->extensions[$row_type] == 'document') continue; //debug only
                    echo "\nprocessed: [$ld][$row_type]: ".@$this->extensions[$row_type]."\n";

                    /* good debug; debug only
                    if($ld == "LD_afrotropicalbirds") {
                        if($row_type == "http://rs.tdwg.org/dwc/terms/taxon") {
                            print_r($harvester->process_row_type($row_type));
                            // exit;
                        }
                    }
                    */
                    
                    self::process_fields($harvester->process_row_type($row_type), $this->extensions[$row_type]);
                }
                else echo "\nun-processed:B [$row_type]: ".@$this->extensions[$row_type]."\n";
            }
            // remove temp dir
            recursive_rmdir($temp_dir); echo ("\n temporary directory removed: " . $temp_dir);
        } //end foreach()

        $this->archive_builder->finalize(TRUE);
        // if($this->debug) print_r($this->debug); //to limit lines of output
    }
    
    function convert_archive_by_adding_higherClassification($params) //called by dwca_utility.php
    {
        $task = $params['task'];
        $resource_type = @$params['resource_type'];
        $this->source_of_hc = $task; //exit("\ntask = [$task]\n"); //$task is either 'gen_hC_using_pID' or 'gen_hC_using_ancestry'
        require_library('connectors/RemoveHTMLTagsAPI');
        require_library('connectors/DwCA_Utility_cmd');
        require_library('connectors/DwCA_MatchTaxa2DH_Functions');
        require_library('connectors/DwCA_MatchTaxa2DH');

        echo "\ndoing this: convert_archive_by_adding_higherClassification()\n";
        $info = self::start();
        $temp_dir = $info['temp_dir'];
        $index = $info['index'];
        // print_r($index); exit;
        /* working but for small taxa files only
        $harvester = $info['harvester'];
        $tables = $info['tables'];
        $records = $harvester->process_row_type('http://rs.tdwg.org/dwc/terms/Taxon');
        */

        // /* even for big taxa files
        $tables = $info['harvester']->tables; // print_r($tables); exit;
        $extensions = array_keys($tables); //print_r($extensions); exit;
        $tbl = "http://rs.tdwg.org/dwc/terms/taxon";
        $meta = $tables[$tbl][0];
        $records = self::carry_over($meta, 'taxon', array('purpose' => 'return_shorten')); //purpose is either 'return' or 'write' or 'return_shorten' for shortened field names.
        echo "\nrecords total: ".count($records)."\n";
        // */

        /*Array( -- by design these are shortened fields
            [tID] => Camellia sinensis
            [sN] => Camellia sinensis
            [hC] => Archaeplastida
            [aK] => 
            [aP] => 
            [aC] => 
            [aF] => 
            [aG] => 
            [Ei] => 
            [inf] => 
            [exc] => 
        )*/

        // /* ---------- new 8Oct2026 - new TB data model
        // (Nov 30, 2026) the hardcoded list of resources (Biochemistry_and_Natu_Prod, Sexual_Syst_and_Char, Algae, Locomotion, Reef_Dwel, TRY_plan_trai, Sensory,
        // Aquatic_Ecol, Botany_Lite) is replaced by the "todo_with_hC" parameter in their commands (Jenkins "03 Generate TB Files")
        if(in_array(@$this->params['todo_with_hC'], array('compute hC only if it is blank', 'overwrite hC with ancestry if available'))) {} //the existing higherClassification doesn't stop it; see generate_higherClassification_field()
        else {
            if($resource_type == 'TB_dwca') {
                if(isset($records[0]['hC'])) {      //has higherClassification
                    recursive_rmdir($temp_dir); echo ("\n temporary directory removed: " . $temp_dir);
                    recursive_rmdir($this->path_to_archive_directory); echo ("\n temporary directory removed: " . $this->path_to_archive_directory); //folder ends with "_working"
                    echo "\nNOTE: Dataset has higherClassification field already. Will NOT compute higherClassification anymore [$task].\n";
                    return false;
                }
            }
            else {} //the rest goes here
        }
        // ---------- */

        if(DwCA_Utility_cmd::can_compute_higherClassification($records[0], $task) || $resource_type == 'TB_dwca') {
            echo "\n1 of 3*\n";
            if(in_array($task, array('gen_hC_using_pID', 'gen_hC_using_pID_and_ancestry'))) self::build_id_name_array($records);
            echo "\n2 of 3*\n";  $records = self::generate_higherClassification_field($records, $this->source_of_hc); //2nd param is either "gen_hC_using_pID" or "gen_hC_using_ancestry"
            /*
            Array
                [0] => http://rs.tdwg.org/dwc/terms/taxon
                [1] => http://rs.gbif.org/terms/1.0/vernacularname
                [2] => http://rs.tdwg.org/dwc/terms/occurrence
                [3] => http://rs.tdwg.org/dwc/terms/measurementorfact
            */
            echo "\n3 of 3*\n";
            foreach($index as $row_type) {

                // /* New: 18Nov2026
                if($val_arr = @$params['excluded_rowtypes']) { //1st client here is Legacy DwCA resources
                    if(in_array($row_type, $val_arr)) continue;
                }
                // */

                $meta = $tables[$row_type][0];
                if(@$this->extensions[$row_type]) { //process only defined row_types
                    if($this->extensions[$row_type] == "taxon") { //ditox
                        $this->shorten_fields = true;
                        self::process_fields($records, $this->extensions[$row_type]);
                        $this->shorten_fields = false;
                    }
                    else {
                        /* old version: self::process_fields($harvester->process_row_type($row_type), $this->extensions[$row_type]); */
                        // /* un-comment in real operation; Remember this
                        self::carry_over($meta, $this->extensions[$row_type]);
                        // */
                    }
                }
                else exit("\nUndefined row_type: [$row_type]\n");
            }
            $this->archive_builder->finalize(TRUE);
        }
        else {
            recursive_rmdir($temp_dir); echo ("\n temporary directory removed: " . $temp_dir);
            echo "\nERROR: Cannot compute higherClassification [$task].\n";
            return false;
        }
        recursive_rmdir($temp_dir); echo ("\n temporary directory removed: " . $temp_dir);
        Functions::start_print_debug($this->debug, $this->resource_id."_DwCA_Util_HC", $this->neo4j_debug_folder, array("Dataset: {$this->resource_id}")); // (Dec 10, 2026) always written, starting with when this run was
        return true;
    }
    function convert_archive_normalized() //this same as above two, but this removes taxa that don't have objects. Only taxa with objects will remain in taxon.tab.
    {
        require_library('connectors/RemoveHTMLTagsAPI');
        echo "\ndoing this: convert_archive_normalized()\n";
        $info = self::start(false, array("timeout" => 172800, 'expire_seconds' => 0));
        $temp_dir = $info['temp_dir'];
        $harvester = $info['harvester'];
        $tables = $info['tables'];
        $index = $info['index'];

        if($records = $harvester->process_row_type("http://eol.org/schema/media/Document"))
        {
            $taxon_ids_with_objects = self::build_taxonIDs_with_objects_array($records);        echo "\n1 of 3\n";
            $records = $harvester->process_row_type('http://rs.tdwg.org/dwc/terms/Taxon');      echo "\n2 of 3\n";
            $records = self::remove_taxa_without_objects($records, $taxon_ids_with_objects);    echo "\n3 of 3\n";
            foreach($index as $row_type) {
                if(@$this->extensions[$row_type]) { //process only defined row_types
                    if($this->extensions[$row_type] == "taxon") self::process_fields($records, $this->extensions[$row_type]);
                    else                                        self::process_fields($harvester->process_row_type($row_type), $this->extensions[$row_type]);
                }
            }
            $this->archive_builder->finalize(TRUE);
        }
        else {
            echo "\nNo data objects for this resource [$this->resource_id].\n";
            recursive_rmdir($this->path_to_archive_directory);
        }
        
        // remove temp dir
        recursive_rmdir($temp_dir);
        echo ("\n temporary directory removed: " . $temp_dir);
        if($this->debug) print_r($this->debug);
    }
    
    //next 2 private functions are for convert_archive_customize_tab()
    private function can_customize($record, $fields)
    {
        foreach($fields as $field) {
            if(!isset($record[$field])) return false;
        }
        return true;
    }
    private function customize_tab($records, $jira, $rowtype = "")
    {
        //------------------------------------------------------------customization start
        if($jira == "DATA-1779") {}
        //------------------------------------------------------------customization end
        echo "\n start taxa count: ".count($records);
        $i = -1;
        foreach($records as $rec) {
            $i++;
            // print_r($rec); exit;
            /*Array( e.g. a media extension
                [http://purl.org/dc/terms/identifier] => 3603194
                [http://rs.tdwg.org/dwc/terms/taxonID] => dc35ea52861f3d5a5be14a4bdd2832c3
                [http://purl.org/dc/terms/type] => http://purl.org/dc/dcmitype/StillImage
                [http://rs.tdwg.org/audubon_core/subtype] => 
                [http://purl.org/dc/terms/format] => image/jpeg
                [http://purl.org/dc/terms/description] => This image revealed the presence of both the <i>human T-cell leukemia type-1 virus</i> (HTLV-1), (also known as the <i>human T lymphotropic virus type-1 virus</i>), and the <i>human immunodeficiency virus</i> (HIV).<br>Created:
                [http://rs.tdwg.org/ac/terms/accessURI] => https://editors.eol.org/other_files/EOL_media/94/3603194.jpg
                [http://rs.tdwg.org/ac/terms/furtherInformationURL] => http://phil.cdc.gov/phil/home.asp
                [http://purl.org/dc/terms/language] => en
                [http://ns.adobe.com/xap/1.0/Rating] => 2.5
                [http://purl.org/dc/terms/audience] => Expert users; General public
                [http://ns.adobe.com/xap/1.0/rights/UsageTerms] => http://creativecommons.org/licenses/publicdomain/
                [http://purl.org/dc/terms/rights] => <B>None</b> - This image is in the public domain and thus free of any copyright restrictions. As a matter of courtesy we request that the content provider be credited and notified in any public or private usage of this image.
                [http://ns.adobe.com/xap/1.0/rights/Owner] => Public Health Image Library
                [http://eol.org/schema/agent/agentID] => 33b5e131211fb3858b3ddf9a6e1c605a
            )*/
            if($jira == "DATA-1779") { //if license is 'public domain', make 'Owner' field blank.
                $license = (string) $rec["http://ns.adobe.com/xap/1.0/rights/UsageTerms"];
                if(in_array($license, $this->public_domains)) {
                    // echo "\nfound criteria [".$records[$i]['http://ns.adobe.com/xap/1.0/rights/Owner']."]";
                    $records[$i]['http://ns.adobe.com/xap/1.0/rights/Owner'] = "";
                    // print_r($records[$i]); exit;
                }
            }
            if($jira == "DATA-1799") { //remove taxon entry when taxonID is missing
                                       //remove media entry when taxonID is missing
                $taxonID = (string) trim($rec["http://rs.tdwg.org/dwc/terms/taxonID"]);
                if(!$taxonID) {
                    /* a diff. case when you want to delete the entire record altogether
                    $records[$i] = NULL;
                    */
                    if($rowtype == "http://rs.tdwg.org/dwc/terms/Taxon") {
                        $this->taxonID_to_use = md5(json_encode($rec))."_eolx";
                        $records[$i]['http://rs.tdwg.org/dwc/terms/taxonID'] = $this->taxonID_to_use;
                    }
                    elseif($rowtype == "http://eol.org/schema/media/Document") {
                        $records[$i]['http://rs.tdwg.org/dwc/terms/taxonID'] = $this->taxonID_to_use;
                    }
                }
            }
            
        }
        $records = array_filter($records); //remove null arrays
        $records = array_values($records); //reindex key
        echo "\n end taxa count: ".count($records);
        return $records;
    }
    function convert_archive_customize_tab($options) //first clients are DATA-1779, DATA-1799. This will customize DwCA extension(s).
    {
        require_library('connectors/RemoveHTMLTagsAPI');
        echo "\ndoing this: convert_archive_customize_tab()\n";
        $info = self::start(); $temp_dir = $info['temp_dir']; $harvester = $info['harvester']; $tables = $info['tables']; $index = $info['index'];
        
        foreach($options['row_types'] as $rowtype) { //process here those extensions that need customization
            $records = $harvester->process_row_type($rowtype);
            $records = self::customize_tab($records, $options['Jira'], $rowtype);
            self::process_fields($records, $this->extensions[strtolower($rowtype)]);
        }

        $options['row_types'] = array_map('strtolower', $options['row_types']); //important step so to have similar lower-case strings
        /* print_r($index); print_r($options['row_types']); exit; */ //check if strings have same case, before to proceed with comparing.

        foreach($index as $row_type) { //process remaining row_types
            if(@$this->extensions[$row_type]) { //process only defined row_types
                if(!in_array($row_type, $options['row_types'])) self::process_fields($harvester->process_row_type($row_type), $this->extensions[$row_type]);
            }
        }
        $this->archive_builder->finalize(TRUE);
        
        recursive_rmdir($temp_dir); echo ("\n temporary directory removed: " . $temp_dir); // remove temp dir
        if($this->debug) print_r($this->debug);
    }

    private function process_fields($records, $class, $generateArchive = true)
    {   //echo "\nProcessing: $class [".count($records)."]...\n"; //good debug - check if some extensions have records
        //start used in validation
        $do_ids = array();
        $taxon_ids = array();
        $ref_ids = array();
        //end used in validation
        $count = 0;
        foreach($records as $rec) {
            // if($count >= 10) break; //debug only
            $count++;
            if    ($class == "vernacular")  $c = new \eol_schema\VernacularName();
            elseif($class == "agent")       $c = new \eol_schema\Agent();
            elseif($class == "reference")   $c = new \eol_schema\Reference();
            elseif($class == "taxon")       $c = new \eol_schema\Taxon();
            elseif($class == "document")    $c = new \eol_schema\MediaResource();
            elseif($class == "occurrence")  $c = new \eol_schema\Occurrence();
            elseif($class == "occurrence_specific")  $c = new \eol_schema\Occurrence_specific(); //1st client is 10088_5097_ENV
            elseif($class == "measurementorfact")   $c = new \eol_schema\MeasurementOrFact();
            elseif($class == "association")   $c = new \eol_schema\Association();
            else exit("\nUndefined class [$class]. Will terminate*.\n");
            
            if($this->resource_id == 'parent_basal_values_Carnivora') { //this actually works. But only goes here during dev. if needed, since MoF is customized in /lib/SDRreportLib.php in real operation
                if($class == "measurementorfact") $c = new \eol_schema\MeasurementOrFact_specific();
            }

            if($this->resource_id == '20_ENV_final') {
                if($class == "measurementorfact") $c = new \eol_schema\MeasurementOrFact_specific();
                if($class == "occurrence") $c = new \eol_schema\Occurrence_specific();
            }

            // if($class == "taxon") print_r($rec);
            
            $keys = array_keys($rec);
            foreach($keys as $key) {
                $temp = pathinfo($key);
                $field = $temp["basename"];

                // some fields have '#', e.g. "http://schemas.talis.com/2005/address/schema#localityName"
                $parts = explode("#", $field);
                if($parts[0]) $field = $parts[0];
                if(@$parts[1]) $field = $parts[1];

                if($this->shorten_fields) $field = DwCA_Utility_cmd::lengthen_field($field);

                //#################### start some validations ---------------------------- put other validations in this block, as needed ################################################
                if($class == "reference") {
                    if($field == "full_reference" && !@$rec[$key] && $field == "title" && !@$rec[$key]) { //meaning full_reference AND title are blank or null
                        $c = false; break;
                    }
                }
                // some reference from DwCA: http://depot.globalbioticinteractions.org/release/org/eol/eol-globi-datasets/0.5/eol-globi-datasets-0.5-darwin-core-aggregated.tar.gz
                // <field index="0" term="http://purl.org/dc/terms/identifier"/>
                // <field index="1" term="http://eol.org/schema/reference/publicationType"/>
                // <field index="2" term="http://eol.org/schema/reference/full_reference"/>
                // <field index="3" term="http://eol.org/schema/reference/primaryTitle"/>
                // <field index="4" term="http://purl.org/dc/terms/title"/>
                
                if(in_array($field, array("accessURI","thumbnailURL","furtherInformationURL"))) {
                    if($val = @$rec[$key]) { //if not blank
                        if(!self::valid_uri_url($val)) { //then should be valid URI or URL
                            // $c = false; break; //you don't totally exclude the entire data_object but just set the field URI/URL to blank
                            $rec[$key] = "";
                            /* To do: investigate more
                            print_r($rec);
                            echo "\nURI/URL [$key] [$val] set to blank because it is invalid.\n";
                            */
                        }
                    }
                }
                
                // not been tested yet. Was working with dwca_utility.php _ 430 -> iNaturalist
                /* should work
                if($class == "document") { //meaning media objecs ---> filter out duplicate data_object identifiers
                    if($field == "identifier") {
                        $do_id = @$rec[$key];
                        if(isset($do_ids[$do_id])) {
                            $c = false; break; //exclude entire data_object entry if id already exists
                        }
                        else $do_ids[$do_id] = '';
                    }
                }
                */

                /* Need to have unique taxon ids. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have already unique taxon ids.
                Useful for e.g. DATA-1724 resource 'plant_forms_habitat_and_distribution'.
                */
                if(in_array($this->resource_id, array("plant_forms_habitat_and_distribution-adjusted", "1000_final", "fwater_marine_image_bank_meta_recoded")) 
                    || in_array(substr($this->resource_id,0,3), array("LD_", "EOL"))) 
                {
                    if($class == "taxon") {
                        if($field == "taxonID") {
                            $taxon_id = @$rec[$key];
                            if(isset($this->taxon_ids[$taxon_id])) {
                                $this->debug['duplicate_taxon_ids'][$taxon_id] = '';
                                $c = false; break; //exclude entire taxon entry if id already exists
                            }
                            else $this->taxon_ids[$taxon_id] = '';
                        }
                    }
                }

                /* Need to have unique occurrenceIDs. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have already unique occurrenceIDs.
                Useful for e.g. DATA-1841 resource '1000_final'.
                */
                if(in_array($this->resource_id, array("1000_final"))) {
                    if($class == "occurrence") {
                        if($field == "occurrenceID") {
                            $occurrence_id = @$rec[$key];
                            if(isset($this->occurrence_ids[$occurrence_id])) {
                                $this->debug['duplicate_occurrence_ids'][$occurrence_id] = '';
                                $c = false; break; //exclude entire taxon entry if id already exists
                            }
                            else $this->occurrence_ids[$occurrence_id] = '';
                        }
                    }
                }

                /* Need to have unique reference ids. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have already unique ref ids.
                Useful for e.g. DATA-1724 resource 'plant_forms_habitat_and_distribution'.
                */
                /*
                Also used for: https://eol-jira.bibalex.org/browse/DATA-1733 --> Shelled_animal_body_mass, added this resource bec. it doesn't have unique ref ids.
                */
                if(in_array($this->resource_id, array("plant_forms_habitat_and_distribution-adjusted", "Shelled_animal_body_mass-adjusted"))) {
                    if($class == "reference") {
                        if($field == "identifier") {
                            $identifier = @$rec[$key];
                            if(isset($ref_ids[$identifier])) {
                                $this->debug['duplicate_ref_ids'][$identifier] = '';
                                $c = false; break; //exclude entire reference entry if id already exists
                            }
                            else $ref_ids[$identifier] = '';
                        }
                    }
                }
                
                /* measurementType must have value. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have non-null measurementType.
                Useful for e.g. https://eol-jira.bibalex.org/browse/DATA-1733 - 'Shelled_animal_body_mass'
                */
                if(in_array($this->resource_id, array("Shelled_animal_body_mass-adjusted"))) {
                    if($class == "measurementorfact") {
                        if($field == "measurementType" && !@$rec[$key]) { //meaning measurementType is blank or null, then exclude entire row.
                            $c = false; break;
                        }
                    }
                }
                
                /* used for resource 145 in lifedesk_combine.php --- taxonID in taxa extension cannot be blank
                if(stripos($this->resource_id, "145") !== false) { //string is found
                    if($class == "taxon") {
                        if($field == "taxonID" && !@$rec[$key]) { //meaning taxonID is blank or null, then compute for taxonID
                            $rec[$key] = str_replace(" ", "_", $rec['scientificName']);
                            echo "\n";
                            print_r($rec);
                            echo "\n taxonID is computed since it is blank \n";
                        }
                    }
                }
                */
                
                /* Need to have unique agent ids. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have already unique ref ids.
                First used for DATA-1569 resource 'lifedesks.tar.gz', connector [lifedesk_eol_export.php] */
                if(in_array($this->resource_id, array("lifedesks")) || in_array(substr($this->resource_id,0,3), array("LD_", "EOL"))) {
                    if($class == "agent") {
                        if($field == "identifier") {
                            $identifier = @$rec[$key];
                            if(isset($this->agent_ids[$identifier])) {
                                $this->debug['duplicate_agent_ids'][$identifier] = '';
                                $c = false; break; //exclude entire agent entry if id already exists
                            }
                            else $this->agent_ids[$identifier] = '';
                        }
                    }
                }

                /* Need to have unique taxon ids. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have already unique taxon ids.*/
                if(in_array($this->resource_id, array("Carrano_2006_meta_recoded"))) {
                    if($class == "taxon") {
                        if($field == "taxonID") {
                            $identifier = @$rec[$key];
                            if(isset($this->taxonIDs[$identifier])) {
                                $this->debug['duplicate taxonIDs'][$identifier] = '';
                                $c = false; break; //exclude entire agent entry if id already exists
                            }
                            else $this->taxonIDs[$identifier] = '';
                        }
                    }
                }
                
                //#################### end some validations ----------------------------  #########################################################################

                $c->$field = $rec[$key];

                // /* new: Oct 19, 2023
                if(in_array($field, array("full_reference", "primaryTitle", "title", "doi", "localityName", "description", "bibliographicCitation", "rights", "title", "namePublishedIn"))) {
                    if(in_array($this->resource_id, array("some_resource_id"))) $c->$field = strip_tags($c->$field);
                    else                                                        $c->$field = RemoveHTMLTagsAPI::remove_html_tags($c->$field);
                }
                // */
                
                // /* ----------------- customized: start to remove specific fields here -----------------
                
                // /* remove in MoF 'determinedBy' -> https://eol-jira.bibalex.org/browse/DATA-1881?focusedCommentId=65624&page=com.atlassian.jira.plugin.system.issuetabpanels:comment-tabpanel#comment-65624
                if($this->resource_id == "cites_taxa") {
                    if($class == "measurementorfact") {
                        if(isset($c->measurementDeterminedBy)) unset($c->measurementDeterminedBy);
                    }
                }
                // */
                
                // ----------------- end ----------------- */

                // if($field == "taxonID") $c->$field = self::get_worms_taxon_id($c->$field); //not used here, only in WoRMS connector
            }//end loop foreach()
            if($generateArchive) {
                if($c) {
                    $this->archive_builder->write_object_to_file($c); //to facilitate validations
                    
                    //start customization here ========================================
                    if($this->resource_id == 24) {
                        if($class == "taxon") {
                            $this->taxon_ids[$c->taxonID] = '';
                            // print_r($c); exit;
                        }
                    }
                    //end customization here ========================================
                }
            }
        } //main loop
        return $count;
    }
    private function carry_over($meta, $class, $options = array('purpose' => 'write'))
    {   //print_r($meta);
        $purpose = $options['purpose'];
        echo "\ncarry_over...[DwCA_Utility.php][$class][$meta->file_uri]\n"; $i = 0; $records = array();
        foreach(new FileIterator($meta->file_uri) as $line => $row) {
            $i++; if(($i % 500000) == 0) echo "\n".number_format($i); // (Dec 17, 2026) every 500,000 (was 100,000)
            if($meta->ignore_header_lines && $i == 1) continue;
            if(!$row) continue;
            // $row = Functions::conv_to_utf8($row); //possibly to fix special chars. but from copied template
            $tmp = explode("\t", $row);
            $rec = array(); $k = 0;

            // print_r($meta->fields); exit;
            foreach($meta->fields as $field) {
                if($purpose == 'return_shorten') {
                    if(in_array($field['term'], array('others', 'http://purl.org/dc/terms/rightsHolder'))) continue;
                    $field['term'] = DwCA_Utility_cmd::shorten_field($field['term']);
                }
                if(!$field['term']) continue;
                $rec[$field['term']] = $tmp[$k];
                $k++;
            }
            $rec = array_map('trim', $rec); // print_r($rec); exit("\ndebug...\n");
            if(isset($rec['dN'])) unset($rec['dN']); //datasetName from taxon.tab from WoRMS
            /*Array(
                [http://rs.tdwg.org/dwc/terms/taxonID] => 90698
                [http://rs.tdwg.org/dwc/terms/parentNameUsageID] => 318
                [http://rs.tdwg.org/dwc/terms/scientificName] => Achromatium
                [http://eol.org/schema/EOLid] => 90698
                [http://rs.tdwg.org/ac/terms/furtherInformationURL] => 
                [http://rs.tdwg.org/dwc/terms/higherClassification] => 
            )
            If shorten:
            Array(
                [tID] => 90698
                [pID] => 318
                [sN] => Achromatium
                [Ei] => 90698
                [fIU] => 
                [hC] => 
            )*/

            if(in_array($purpose, array('return', 'return_shorten'))) $records[] = $rec;
            elseif($purpose == 'write') {
                $uris = array_keys($rec);            
                if    ($class == "vernacular")                  $o = new \eol_schema\VernacularName();
                elseif($class == "agent")                       $o = new \eol_schema\Agent();
                elseif($class == "reference")                   $o = new \eol_schema\Reference();
                elseif($class == "taxon")                       $o = new \eol_schema\Taxon();
                elseif($class == "document")                    $o = new \eol_schema\MediaResource();
                // elseif($class == "occurrence")                  $o = new \eol_schema\Occurrence();
                elseif($class == "occurrence")                  $o = new \eol_schema\Occurrence_specific();
                elseif($class == "occurrence_specific")         $o = new \eol_schema\Occurrence_specific(); //1st client is 10088_5097_ENV
                // elseif($class == "measurementorfact")           $o = new \eol_schema\MeasurementOrFact();
                elseif($class == "measurementorfact")           $o = new \eol_schema\MeasurementOrFact_specific();
                elseif($class == "measurementorfact_specific")  $o = new \eol_schema\MeasurementOrFact_specific();
                elseif($class == "association")                 $o = new \eol_schema\Association();
                else exit("\nUndefined class [$class]. Will terminate**.\n");                
                foreach($uris as $uri) {
                    $field = pathinfo($uri, PATHINFO_BASENAME);
                    // echo "\n[$field]";
                    // some fields have '#', e.g. "http://schemas.talis.com/2005/address/schema#localityName"
                    $parts = explode("#", $field);
                    if($parts[0]) $field = $parts[0];
                    if(@$parts[1]) $field = $parts[1];
                    // echo " - [$field]";

                    $o->$field = $rec[$uri];
                }

                // /* New: needed validations
                if($class == "document") { //if object is text type then description cannot be blank.
                    if($o->type == 'http://purl.org/dc/dcmitype/Text') {
                        if(!$o->description) continue;
                    }
                    $this->debug[$this->resource_id.' Titles'][@$o->title] = '';
                }
                // */

                /* Need to have unique occurrenceIDs. It is confined to a pre-defined list of resources bec. it is memory intensive and most resources have already unique occurrenceIDs.*/
                if(in_array($this->resource_id, array("PlantFormsHabiDistrib_taxaFixed", "EVA_taxaFixed"))) {
                    if($class == "occurrence") {
                        $occurrence_id = $o->occurrenceID;
                        if(isset($this->occurrence_ids[$occurrence_id])) {
                            $this->debug['duplicate_occurrence_ids'][$occurrence_id] = '';
                            continue;
                        }
                        else $this->occurrence_ids[$occurrence_id] = '';
                    }
                }

                $this->archive_builder->write_object_to_file($o);
            }
            // if($i >= 10) break; //debug only
        }
        if(in_array($purpose, array('return', 'return_shorten'))) return $records;
    }
    function build_id_name_array($records)
    {
        foreach($records as $rec) {
            //obsolete
            // $taxon_id = (string) $rec["http://rs.tdwg.org/dwc/terms/taxonID"];
            // $this->id_name[$taxon_id]['scientificName'] = (string) $rec["http://rs.tdwg.org/dwc/terms/scientificName"];
            // $this->id_name[$taxon_id]['parentNameUsageID'] = (string) $rec["http://rs.tdwg.org/dwc/terms/parentNameUsageID"];

            $taxon_id = (string) $rec["tID"];
            $this->id_name[$taxon_id]['sN'] = (string) $rec["sN"];
            $this->id_name[$taxon_id]['pID'] = (string) $rec["pID"];
            if($this->source_of_hc == 'gen_hC_using_pID_and_ancestry') $this->id_name[$taxon_id]['tR'] = strtolower(trim((string) @$rec["tR"])); // (Dec 31, 2026) for get_higherClassification_merged()
        }
    }
    private function generate_higherClassification_field($records, $source_of_hc = "gen_hC_using_pID")
    {   /* e.g. $rec
        Array
            [http://rs.tdwg.org/dwc/terms/taxonID] => 5e2712849c197671c260f53809836273
            [http://rs.tdwg.org/dwc/terms/scientificName] => Passerina leclancherii leclancherii Lafresnaye, 1840
            [http://rs.tdwg.org/dwc/terms/parentNameUsageID] => 49fc924007e33cc43908fed677d5499a
        */
        if($source_of_hc == 'gen_hC_using_pID') {
            $i = -1; $total = count($records);
            foreach($records as $rec) { $i++;
                /*Array( e.g. Brazilian Flora
                    [tID] => 12
                    [fIU] => http://reflora.jbrj.gov.br/reflora/listaBrasil/FichaPublicaTaxonUC/FichaPublicaTaxonUC.do?id=FB12
                    [aID] => 
                    [pID] => 120181
                    [sN] => Agaricales
                    [nPI] => 
                    [aK] => Fungi
                    [aP] => Basidiomycota
                    [aC] => 
                    [aO] => Agaricales
                    [aF] => 
                    [aG] => 
                    [tR] => order
                    [sNA] => 
                    [tS] => accepted
                    [m] => 2018-08-10 11:58:06.954
                )*/
                if(($i % 10000) == 0) echo "\n".number_format($i). " of $total";
                if($rec['pID']) {
                    if($higherClassification = self::get_higherClassification($rec)) {}
                    else $higherClassification = self::get_higherClassification_ancestry($rec);
                }
                else     $higherClassification = self::get_higherClassification_ancestry($rec);
                $records[$i]["hC"] = $higherClassification; //assign value to main $records -> UNCOMMENT in real operation
                // print_r($records[$i]); exit("\nelix 1\n");
            } //end foreach()
        }
        elseif($source_of_hc == 'gen_hC_using_ancestry') {
            $i = -1; $total = count($records);
            foreach($records as $rec) { $i++;
                if(($i % 10000) == 0) echo "\n".number_format($i). " of $total";
                if($higherClassification = self::get_higherClassification_ancestry($rec)) {}
                else {
                    if(@$rec['pID']) $higherClassification = self::get_higherClassification($rec);
                }
                if($this->params['resource_type'] == 'TB_dwca') {
                    
                    if(@$this->params['todo_with_hC'] == 'overwrite hC with ancestry if available') { //(Nov 30, 2026; was hardcoded for 23073330_Botany_Lite) the hC from the ancestry columns replaces the existing one; if none, the existing one is kept
                        if($higherClassification) $records[$i]["hC"] = $higherClassification;
                    }
                    else {
                        if(!@$records[$i]["hC"]) $records[$i]["hC"] = $higherClassification; //only assign if it is blank; orig
                    }

                }
                else $records[$i]["hC"] = $higherClassification; //assign value to main $records -> UNCOMMENT in real operation
            } //end foreach()
        }
        elseif($source_of_hc == 'gen_hC_using_pID_and_ancestry') { // (Dec 31, 2026) Brazilian Flora, WoRMS: see get_higherClassification_merged()
            $this->hc_merge_stats = array();
            $i = -1; $total = count($records);
            foreach($records as $rec) { $i++;
                if(($i % 10000) == 0) echo "\n".number_format($i). " of $total";
                $records[$i]["hC"] = self::get_higherClassification_merged($rec);
            }
            echo "\n\nhigherClassification from the parent chain and the kingdom..genus columns (ContentImport #54, Katja, Dec 30, 2026):";
            foreach($this->hc_merge_stats as $k => $n) echo "\n  $k: " . number_format($n);
            echo "\n";
        }
        return $records;
    }
    private function get_higherClassification_merged($rec)
    {   /* (Dec 31, 2026) task 'gen_hC_using_pID_and_ancestry', for datasets whose kingdom..genus columns and parentNameUsageID chains complement
           each other (Brazilian Flora, WoRMS). Katja (ContentImport #54, comments 8227147717, 8229691755, 8230870319): merge the two.
           1. The chain: the taxon's parents (parentNameUsageID, followed up; cycle-safe; it stops at a parent not in the file), top first, each
              as its canonical name (hc_canonical()) and its taxonRank. Left out: the chain's top if named in HC_ROOT_NAMES_LEFT_OUT (WoRMS's root Biota), subgenera (their
              canonical name is the genus again), placeholders (see hc_placeholder()) and blank names.
           2. The kingdom..genus columns: each name not already on the chain is added at its place in HC_RANK_SEQUENCE: right after the chain's
              last name whose rank is at or above it, else at the top. Names without a rank in the sequence (e.g. WoRMS's Osteichthyes) keep
              their place on the chain. A value with a non-letter is compared and written as its canonical name (Brazilian Flora's hybrid genus
              "×Butyagrus" is "Butyagrus" on the chain). Left out: blanks, placeholders, the taxon's own name, and a column whose rank the chain already has
              under another name (the chain wins, Katja's general rule; e.g. WoRMS's Dolichodasys: family Redudasyidae, not Cephalodasyidae).
           (Dec 31, 2026) A group's "incertae sedis" in the columns (hc_group_placeholder(), e.g. WoRMS's "Plantae incertae sedis") is kept, written
           as is (tags removed): the Ancestry Index maps such names to their group (e.g. "Plantae incertae sedis" -> Plants; 18 of its entries), and
           without them step 3 lost 20 WoRMS matches (Caldithrix, Aoujgalia, Ressericonella, ...). It keeps its place by its rank but doesn't hold that
           rank. Only the columns' ones, as in the hC the index was made with (columns only, before Dec 31): one only on the chain can hide an
           entry that must end the hC (e.g. ".*?\|Chromista\|$" for Chromera, whose parent is "Chromista incertae sedis"), so the chain's are left out.
           Step 7's "ancestry_in_hC": 1 removes these names from the published higherClassification (conv_keep_trait_taxa()).
           A taxon without a parent link gets the column names only. Returns e.g. 'Plantae|Tracheophyta|Liliopsida|Poales|Poaceae|Bambusoideae|Merostachys|'. */
        static $pos = null; if($pos === null) $pos = array_flip(self::HC_RANK_SEQUENCE);
        $st = &$this->hc_merge_stats;
        // 1. the chain
        $chain = array(); $seen = array((string) $rec['tID'] => ''); $p = trim((string) @$rec['pID']);
        while($p !== '' && isset($this->id_name[$p]) && !isset($seen[$p])) {
            $seen[$p] = '';
            $node = &$this->id_name[$p];
            if(!isset($node['cN'])) $node['cN'] = self::hc_canonical($node['sN'], (string) @$node['tR']); // cached: WoRMS has 462,022 taxa
            $name = $node['cN']; $rank = (string) @$node['tR'];
            $is_top = ($up = trim((string) $node['pID'])) === '' || $up === $p || !isset($this->id_name[$up]);
            if($is_top && in_array($name, self::HC_ROOT_NAMES_LEFT_OUT))            @$st['chain: left out, its top ' . $name]++; // not Brazilian Flora's genus Biota Endl.
            elseif($rank == 'subgenus')                                              @$st['chain: left out, subgenus']++;
            elseif(self::hc_placeholder($name) || self::hc_placeholder($node['sN'])) @$st['chain: left out, placeholder (NA, incertae sedis)']++;
            elseif($name !== '') $chain[] = array($name, $rank);
            $p = trim((string) $node['pID']);
            unset($node);
        }
        $chain = array_reverse($chain); // top first
        if(count($seen) == 1) @$st['taxa without a parent link (column names only)']++;
        else @$st[$chain ? 'taxa with a parent chain' : 'taxa whose parents were all left out (column names only)']++;
        // 2. the column names
        if($own = trim((string) @$rec['cN'])) {}
        elseif(($own = self::hc_group_placeholder((string) @$rec['sN'])) !== '') {} // e.g. the taxon "Plantae incertae sedis" itself
        else $own = self::hc_canonical((string) @$rec['sN'], strtolower(trim((string) @$rec['tR'])));
        $names = array(); $ranks = array(); // $ranks: the ranks the chain holds (not by a group's "incertae sedis")
        foreach($chain as $c) { $names[$c[0]] = ''; if($c[1] !== '' && empty($c[2])) $ranks[$c[1]] = ''; }
        $added = 0;
        foreach(self::HC_COLUMN_RANKS as $field => $rank) {
            $v = trim((string) @$rec[$field]);
            if($v === '') continue;
            if(($g = self::hc_group_placeholder($v)) !== '') { // (Dec 31, 2026) kept for step 3's Ancestry Index (see above)
                if($g == $own || isset($names[$g])) continue;
                if(isset($ranks[$rank])) { @$st["columns: left out, a group's \"incertae sedis\" where the chain has a real $rank"]++; continue; }
                $at = 0;
                foreach($chain as $k => $c) if(isset($pos[$c[1]]) && $pos[$c[1]] <= $pos[$rank]) $at = $k + 1;
                array_splice($chain, $at, 0, array(array($g, $rank, 1)));
                $names[$g] = ''; @$st['columns: kept for name matching, a group\'s "incertae sedis" (step 7 removes it)']++;
                continue;
            }
            if(self::hc_placeholder($v)) { @$st['columns: left out, placeholder (NA, "Incertae sedis" alone)']++; continue; }
            if(preg_match('/[^\p{L}-]/u', $v)) $v = self::hc_canonical($v, $rank); // e.g. Brazilian Flora's hybrid genus "×Butyagrus" -> "Butyagrus", as on the chain
            if($v === '' || $v == $own || isset($names[$v])) continue;
            if(isset($ranks[$rank])) { @$st["columns: left out, the chain has another $rank (the chain wins)"]++; continue; }
            $at = 0; // right after the last name ranked at or above it
            foreach($chain as $k => $c) if(isset($pos[$c[1]]) && $pos[$c[1]] <= $pos[$rank]) $at = $k + 1;
            array_splice($chain, $at, 0, array(array($v, $rank)));
            $names[$v] = ''; $ranks[$rank] = ''; $added++;
        }
        if($added) { @$st['taxa with column names added to the chain']++; @$st['column names added to the chain']+= $added; }
        $out = array_values(array_unique(array_map(fn($c) => $c[0], $chain)));
        if(!$out) { @$st['taxa with an empty higherClassification']++; return ''; }
        return implode('|', $out) . '|';
    }
    private static function hc_canonical($name, $rank)
    {   /* (Dec 31, 2026) the canonical name, after HTML tags and entities are removed: 643 WoRMS names have them, e.g.
           "Aristeidae Wood-Mason <i>in</i> Wood-Mason & Alcock, 1891" -> "Aristeidae" (Functions::canonical_form() alone gives "Aristeidae <i>in</i>").
           A name ranked genus or above, or whose rank isn't below genus in HC_RANK_SEQUENCE (blank, or e.g. WoRMS's Osteichthyes), is one word: only the
           first word is kept. Functions::canonical_form() can take a non-ASCII author for a second word: "Affinetrina Łuczkowska, 1972" -> "Affinetrina uczkowska". */
        static $pos = null; if($pos === null) $pos = array_flip(self::HC_RANK_SEQUENCE);
        $name = trim(html_entity_decode(strip_tags((string) $name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $can = trim((string) Functions::canonical_form($name));
        if(!isset($pos[$rank]) || $pos[$rank] <= $pos['genus']) $can = explode(' ', $can)[0];
        return $can;
    }
    private static function hc_placeholder($name)
    {   // (Dec 31, 2026) not a taxon name: "NA" (Brazilian Flora's empty columns) or any "incertae sedis" (e.g. WoRMS's "Caenogastropoda incertae sedis";
        // \s: also with no-break spaces, as WoRMS's "Septemchitonida incertae sedis", which "incertae sedis" alone missed)
        $name = trim((string) $name);
        return strtoupper($name) === 'NA' || preg_match('/incertae\s+sedis/iu', $name);
    }
    private static function hc_group_placeholder($name)
    {   /* (Dec 31, 2026) a group's "incertae sedis", returned as written (HTML tags and entities removed, spaces collapsed), else '':
           "Plantae incertae sedis", "Achelata <i>incertae sedis</i>" -> "Achelata incertae sedis", "Coccolithophyceae ordo incertae sedis".
           Not: "Incertae sedis" alone (Brazilian Flora), or a species of one ("Antarcturidae incertae sedis alcicornis Whitelegge, 1904").
           The Ancestry Index (step 3) maps such names to their group, e.g. "Mollusca incertae sedis" -> Mollusca. */
        if(stripos((string) $name, 'incertae') === false) return '';
        $name = preg_replace('/\s+/u', ' ', trim(html_entity_decode(strip_tags((string) $name), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return preg_match('/^\p{Lu}[\p{L}-]*(?: \p{Ll}+)? (?i:incertae sedis)$/u', $name) ? $name : '';
    }
    private function get_higherClassification_ancestry($rec)
    {
        // print_r($rec); exit("\n111 222\n");
        // /* canonicalName should be excluded in hC
        if($canonicalName = @$rec['cN']) {} //canonicalName
        elseif($canonicalName = Functions::canonical_form($rec['sN'])) {} //scientificName
        else $canonicalName = false;
        // */

        $hc_from_ancestry = DwCA_MatchTaxa2DH::get_names_from_ancestry($rec, $canonicalName); //2nd param is excluded name
        if($hc_from_ancestry) { //exit("\nhere 1\n");
            $hc_from_ancestry = implode("|", $hc_from_ancestry)."|"; 
            // print_r($rec); exit("\n[$hc_from_ancestry]\n333 444\n");
            return $hc_from_ancestry;
        }
    }
    private function get_higherClassification($rek)
    {
        $unique = array();
        $parent_id = $rek['pID']; //$rek['http://rs.tdwg.org/dwc/terms/parentNameUsageID'];
        $str = "";
        // print_r($rek); exit("\nxxx yyy\n");
        while($parent_id) {
            if($parent_id) { //echo "[$parent_id]";
                // $str .= Functions::canonical_form(trim(@$this->id_name[$parent_id]['scientificName']))."|";
                $str .= Functions::canonical_form(trim(@$this->id_name[$parent_id]['sN'] ?? ""))."|";
                $parent_id = @$this->id_name[$parent_id]['pID']; //@$this->id_name[$parent_id]['parentNameUsageID'];
                if(isset($unique[$parent_id])) break;
                else $unique[$parent_id] = '';
            }
        }
        $str = substr($str, 0, strlen($str)-1);
        // echo "\norig: [$str]";
        $arr = explode("|", $str);
        $arr = array_map('trim', $arr);
        $arr = array_reverse($arr);
        $str = trim(implode("|", $arr));
        if($str) $str .= "|";
        // $str = self::add_kingdom_2hC_from_ancestry_if_needed($records); //I planned it but not pursued as suggested by Katja: https://github.com/EOL/ContentImport/issues/51#issuecomment-5917397368
        return $str;
    }
    private function can_compute_higherClassification($records)
    {
        if(!isset($records[0]["http://rs.tdwg.org/dwc/terms/taxonID"])) return false;
        if(!isset($records[0]["http://rs.tdwg.org/dwc/terms/scientificName"])) return false;
        if(!isset($records[0]["http://rs.tdwg.org/dwc/terms/parentNameUsageID"])) return false;
        return true;
    }
    private function valid_uri_url($str)
    {
        $str = str_ireplace('http', 'http', $str); //bec some have something like Http://...
        if(substr($str,0,7) == "http://") return true;
        elseif(substr($str,0,8) == "https://") return true;
        return false;
    }
    //ends here 
    
    //=====================================================================================================================
    //start functions for the interface tool "genHigherClass"
    //=====================================================================================================================
    function tool_generate_higherClassification($file)
    {   exit("<br>\nThis maybe obsolete\n<br>");
        if($records = self::create_records_array($file)) {
            self::build_id_name_array($records);                                //echo "\n1 of 3\n";
            $records = self::generate_higherClassification_field($records);     //echo "\n2 of 3\n";
            $fields = self::normalize_fields($records[0]);

            //start write to file
            // $file = str_replace(".", "_higherClassification.", $file);
            if(!($f = Functions::file_open($file, "w"))) return;
            fwrite($f, implode("\t", $fields)."\n");
            foreach($records as $rec) fwrite($f, implode("\t", $rec)."\n");
            fclose($f);
            // echo "\n3 of 3\n";
            return true;
        }
        else return false;
    }
    function create_records_array($file)
    {
        $records = array();
        $i = 0;
        foreach(new FileIterator($file) as $line => $row) {
            $i++;
            if($i == 1) {
                $fields = explode("\t", $row);
                $k = 0;
                foreach($fields as $field) { //replace it with the long field URI
                    if($field == "taxonID") $fields[$k] = "http://rs.tdwg.org/dwc/terms/taxonID";
                    elseif($field == "scientificName") $fields[$k] = "http://rs.tdwg.org/dwc/terms/scientificName";
                    elseif($field == "parentNameUsageID") $fields[$k] = "http://rs.tdwg.org/dwc/terms/parentNameUsageID";
                    $k++;
                }
            }
            else {
                $rec = array();
                $cols = explode("\t", $row);
                $k = 0;
                foreach($fields as $field) {
                    $rec[$field] = @$cols[$k];
                    $k++;
                }
                if($rec) {
                    if($i == 3) { //can check this early if we can compute for higherClassification
                        if(!self::can_compute_higherClassification($records)) return false;
                    }
                    $records[] = $rec;
                }
            }
        }
        return $records;
    }
    private function normalize_fields($arr)
    {
        $fields = array_keys($arr);
        $k = 0;
        foreach($fields as $field) {
            $fields[$k] = pathinfo($field, PATHINFO_FILENAME);
            $k++;
        }
        return $fields;
    }
    //=====================================================================================================================
    //end functions for the interface tool "genHigherClass"
    //=====================================================================================================================

    // these 2 functions used in convert_archive_normalized()
    private function build_taxonIDs_with_objects_array($records)
    {
        $taxon_ids = array();
        foreach($records as $rec) {
            $taxon_id = (string) $rec["http://rs.tdwg.org/dwc/terms/taxonID"];
            $taxon_ids[$taxon_id] = '';
        }
        return array_keys($taxon_ids);
    }
    private function remove_taxa_without_objects($records, $taxon_ids_with_objects)
    {
        echo "\n start taxa count: ".count($records);
        $i = -1;
        foreach($records as $rec) {
            $i++;
            $taxon_id = (string) $rec["http://rs.tdwg.org/dwc/terms/taxonID"];
            $taxon_status = (string) @$rec["http://rs.tdwg.org/dwc/terms/taxonomicStatus"];
            if(!in_array($taxon_id, $taxon_ids_with_objects) && !in_array($taxon_status, array("synonym"))) $records[$i] = null;
        }
        $records = array_filter($records); //remove null arrays
        $records = array_values($records); //reindex key
        echo "\n end taxa count: ".count($records);
        return $records;
    }

    //=====================================================================================================================
    //start OTHER functions
    //=====================================================================================================================
    function count_records_in_dwca($download_options = array("timeout" => 172800, 'expire_seconds' => 60*60*24*1))
    {
        if(!($info = self::start(false, $download_options))) return;
        $temp_dir = $info['temp_dir'];
        $harvester = $info['harvester'];
        $tables = $info['tables'];
        $index = $info['index'];

        $totals = array();
        foreach($index as $row_type) {
            $count = self::process_fields($harvester->process_row_type($row_type), $this->extensions[$row_type], false); //3rd param = false means count only, no archive will be generated
            $totals[$row_type] = $count;
        }
        print_r($totals);
        // remove temp dir
        recursive_rmdir($temp_dir);
        echo ("\n temporary directory removed: " . $temp_dir);
    }
    function lookup_values_in_dwca($download_options = array("timeout" => 172800, 'expire_seconds' => 60*60*24*1), $params = 'always_has_value')
    {
        if(!($info = self::start(false, $download_options))) return;
        $temp_dir = $info['temp_dir'];
        $harvester = $info['harvester'];
        $tables = $info['tables'];
        $index = $info['index'];

        $tables = $info['harvester']->tables; 
        // print_r($index); print_r($tables); exit;

        $row_type = $params['row_type'];
        $column = $params['column'];
        $meta = $tables[$row_type][0];

        // /* new feature: for country and waterbody checklists
        $sought_field       = @$params['sought_field'];
        $sought_field_value = @$params['sought_field_value'];
        // */

        $i = 0;
        foreach(new FileIterator($meta->file_uri) as $line => $row) {
            $i++; if(($i % 200000) == 0) echo "\n".number_format($i);
            if($meta->ignore_header_lines && $i == 1) continue;
            if(!$row) continue;
            $row = Functions::conv_to_utf8($row); //possibly to fix special chars
            $tmp = explode("\t", $row);
            $rec = array(); $k = 0;
            foreach($meta->fields as $field) {
                if(!$field['term']) continue;
                $rec[$field['term']] = $tmp[$k];
                $k++;
            }
            // print_r($rec); exit;

            if($sought_field && $sought_field_value) { //new feature
                if($rec[$sought_field] == $sought_field_value) $trait_value = $rec[$column];
            }
            else $unique[$rec[$column]] = ''; //orig
        }

        if(self::if_dwca_is_national_or_waterbody_checklist($this->dwca_file)) {
            $unique['Total Taxa'] = self::count_taxa_in_checklist($tables['http://rs.tdwg.org/dwc/terms/taxon'][0]);
            $unique['Trait URI'] = $trait_value;
        }

        // /* un-comment in real operation
        // remove temp dir
        recursive_rmdir($temp_dir);
        echo ("\n temporary directory removed: " . $temp_dir);
        // */

        // print_r($unique);
        return $unique;
    }
    private function count_taxa_in_checklist($meta)
    {
        $i = 0; $final = 0;
        foreach(new FileIterator($meta->file_uri) as $line => $row) {
            $i++; if(($i % 200000) == 0) echo "\n".number_format($i);
            if($meta->ignore_header_lines && $i == 1) continue;
            if(!$row) continue;
            $row = Functions::conv_to_utf8($row); //possibly to fix special chars
            $tmp = explode("\t", $row);
            $rec = array(); $k = 0;
            foreach($meta->fields as $field) {
                if(!$field['term']) continue;
                $rec[$field['term']] = $tmp[$k];
                $k++;
            }
            // print_r($rec); exit("\nelix 1\n");
            /*Array(
                [http://rs.tdwg.org/dwc/terms/taxonID] => 3
                [http://rs.tdwg.org/dwc/terms/scientificName] => Bacteria
                [http://rs.tdwg.org/dwc/terms/taxonRank] => kingdom
                [http://rs.tdwg.org/dwc/terms/scientificNameAuthorship] => 
                [http://rs.gbif.org/terms/1.0/canonicalName] => Bacteria
                [http://rs.tdwg.org/ac/terms/furtherInformationURL] => 
                [http://rs.tdwg.org/dwc/terms/parentNameUsageID] => 
                [http://rs.tdwg.org/dwc/terms/taxonomicStatus] => 
            )*/
            if($rec['http://rs.tdwg.org/ac/terms/furtherInformationURL']) $final++; //only taxa with furtherInformationURL are those with Present info.
        }
        return $final;
    }
    private function if_dwca_is_national_or_waterbody_checklist($dwca)
    {
        $basename = pathinfo($dwca, PATHINFO_BASENAME);
        if(substr($basename,0,3) == "SC_" || substr($basename,0,2) == "c_") return true;
        return false;
    }
    function get_uri_value($raw, $uri_values) //$raw e.g. "Philippines" ---- good func but not yet used, soon...
    {
        if($uri = @$uri_values[$raw]) return $uri;
        else {
            switch ($raw) { //put here customized mapping
                case "United States of America":    return "http://www.wikidata.org/entity/Q30";
                case "Port of Entry":               return false; //"DO NOT USE"
            }
        }
        return false;
    }
    //=====================================================================================================================
    //end OTHER functions
    //=====================================================================================================================

}
?>