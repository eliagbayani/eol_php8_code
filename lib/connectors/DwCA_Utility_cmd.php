<?php
namespace php_active_record;
/* connector: [generate_cmd.php]
              [generate_cmd_gbif.php] - for GBIF backbone pruning
Processes any DwCA taxon extension (taxon.tab/txt/tsv).
Using the parentNameUsageID, generates a new DwCA with a new taxon column: http://rs.tdwg.org/dwc/terms/higherClassification
User Warning: Undefined property `rights` on eol_schema\Taxon as defined by `http://rs.tdwg.org/dwc/xsd/tdwg_dwcterms.xsd` in /opt/homebrew/var/www/eol_php_code/vendor/eol_content_schema_v2/DarwinCoreExtensionBase.php on line 168
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class DwCA_Utility_cmd
{
    function __construct($folder = NULL, $dwca_file = NULL)
    {
        if($folder) {
            $this->resource_id = $folder;
            $this->path_to_archive_directory = CONTENT_RESOURCE_LOCAL_PATH . '/' . $folder . '_working/';
            $this->archive_builder = new \eol_schema\ContentArchiveBuilder(array('directory_path' => $this->path_to_archive_directory));
        }
        $this->dwca_file = $dwca_file;
        $this->download_options = array('download_wait_time' => 2000000, 'timeout' => 1200, 'download_attempts' => 2, 'delay_in_minutes' => 1, 'resource_id' => 26);
        $this->download_options["expire_seconds"] = false; //debug - false means it will use cache
        $this->debug = array();
        
        /* Please take note of some Meta XML entries have upper and lower case differences */
        $this->extensions = array("http://rs.gbif.org/terms/1.0/vernacularname"     => "vernacular",
                                  "http://rs.tdwg.org/dwc/terms/occurrence"         => "occurrence",
                                  "http://rs.tdwg.org/dwc/terms/measurementorfact"  => "measurementorfact",
                                  "http://rs.tdwg.org/dwc/terms/taxon"              => "taxon",
                                  "http://eol.org/schema/media/document"            => "document",
                                  "http://rs.gbif.org/terms/1.0/reference"          => "reference",
                                  "http://eol.org/schema/agent/agent"               => "agent",
                                  //start of other row_types:
                                  "http://rs.gbif.org/terms/1.0/description"        => "document",
                                  "http://rs.gbif.org/terms/1.0/multimedia"         => "document",
                                  );
                                  /*
                                  [1] => http://rs.gbif.org/terms/1.0/speciesprofile
                                  [6] => http://rs.gbif.org/terms/1.0/typesandspecimen
                                  [7] => http://rs.gbif.org/terms/1.0/distribution
                                  */
    }

    private function start()
    {
        require_library('connectors/INBioAPI');
        $func = new INBioAPI();
        $paths = $func->extract_archive_file($this->dwca_file, "meta.xml", array('timeout' => 172800, 'expire_seconds' => true)); //true means it will re-download, will not use cache. Set TRUE when developing
        $archive_path = $paths['archive_path'];
        $temp_dir = $paths['temp_dir'];
        $harvester = new ContentArchiveReader(NULL, $archive_path);
        $tables = $harvester->tables;
        $index = array_keys($tables);
        if(!($tables["http://rs.tdwg.org/dwc/terms/taxon"][0]->fields)) { // take note the index key is all lower case
            debug("Invalid archive file. Program will terminate.");
            return false;
        }
        return array("harvester" => $harvester, "temp_dir" => $temp_dir, "tables" => $tables, "index" => $index);
    }

    /* moved inside create_records_array()
    private function build_id_name_array($records)
    {
        foreach($records as $rec) {
            // [tID] => 6de0dc42e8f4fc2610cb4287a4505764
            // [sN] => Accipiter cirrocephalus rosselianus Mayr, 1940
            $taxon_id = (string) $rec["tID"];
            $this->id_name[$taxon_id]['sN'] = (string) $rec["sN"];
            $this->id_name[$taxon_id]['pID'] = (string) $rec["pID"];
        }
    }
    */
    
    /* old version, doesn't scale
    private function generate_higherClassification_field($records)
    {   
        // e.g. $rec
        // Array
        //     [tID] => 5e2712849c197671c260f53809836273
        //     [sN] => Passerina leclancherii leclancherii Lafresnaye, 1840
        //     [pID] => 49fc924007e33cc43908fed677d5499a
        $i = 0;
        foreach($records as $rec) {
            $higherClassification = self::get_higherClassification($rec);
            $records[$i]["hC"] = $higherClassification; //assign value to main $records -> UNCOMMENT in real operation
            $i++;
        }
        return $records;
    }
    */
    private function generate_higherClassification_field($file)
    {
        $filename_tmp = str_replace("temp/", "temp/temp_", $file);
        $f = Functions::file_open($filename_tmp, "w");
        $i = 0;
        foreach(new FileIterator($file) as $line => $row) {
            $i++;
            if($i == 1) {
                $fields = explode("\t", $row);
                $fields[] = "higherClassification";
                fwrite($f, implode("\t", $fields)."\n");
                $fieldz = $fields; //no criteria needed, for normal operation
            }
            else {
                $rec = array();
                $cols = explode("\t", $row);
                $k = 0;
                foreach($fields as $field) {
                    $short_field = self::shorten_field($field);
                    if(in_array($field, $fieldz)) $rec[$short_field] = @$cols[$k];
                    $k++;
                }
                if($rec) {
                    $higherClassification = self::get_higherClassification($rec);
                    $rec["hC"] = $higherClassification;
                    fwrite($f, implode("\t", $rec)."\n");
                }
            }
        }
        fclose($f);
    }
    
    private function get_higherClassification($rek)
    {
        $parent_id = $rek['pID'];
        $str = "";
        $saved_id = array();
        while($parent_id) {
            if($parent_id) {
                // /* new block: Feb 9, 2022 --- prevented infinite loop
                if(isset($saved_id[$parent_id])) break;
                else $saved_id[$parent_id] = '';
                // */
                $str .= Functions::canonical_form(trim(@$this->id_name[$parent_id]['sN'] ?? ''))."|";
                $parent_id = @$this->id_name[$parent_id]['pID'];
            }
        }
        $str = substr($str, 0, strlen($str)-1); // echo "\norig: [$str]";
        $arr = explode("|", $str);
        $arr = array_map('trim', $arr);
        $arr = array_reverse($arr);
        $str = trim(implode("|", $arr)); // echo "\n new: [$str]\n";
        if($str) $str .= "|";
        return $str;
    }

    public static function can_compute_higherClassification($single_rec, $what = 'gen_hC_using_pID')
    {
        if(in_array($what, array('gen_hC_using_pID', 'gen_hC_using_pID_and_ancestry'))) { // (Dec 31, 2026) the merge needs the parent links too
            if(!isset($single_rec["tID"])) return false;
            if(!isset($single_rec["sN"])) return false;
            if(!isset($single_rec["pID"])) return false;
            return true;
        }
        elseif($what == 'gen_hC_using_ancestry') {
            $ancestry = array('kingdom', 'phylum', 'class', 'order', 'family', 'genus');
            $hits = 0;
            foreach($ancestry as $field) {
                $field = self::shorten_field($field);
                if(isset($single_rec[$field])) $hits++;
            }
            if($hits > 0) return true;
        }
    }
    //ends here     
    //=====================================================================================================================
    //start functions for the interface tool "genHigherClass" ---> used in form submit tool
    //=====================================================================================================================
    function tool_generate_higherClassification($file)
    {
        if(self::create_records_array($file)) {
            self::generate_higherClassification_field($file);
            /* important step: rename from: [temp/temp_1509427898.tab] to: [temp/1509427898.tab] */
            unlink($file);
            //long-cut since Functions::file_rename didn't work
            $filename_tmp = str_replace("temp/", "temp/temp_", $file);
            if(copy($filename_tmp, $file)) unlink($filename_tmp);
            return true;
        }
        else return false;
    }
    private function create_records_array($file)
    {
        $i = 0;
        foreach(new FileIterator($file) as $line => $row) {
            $i++;
            if($i == 1) {
                $fields = explode("\t", $row);
                /* original scheme
                // this is for specific resource criteria
                if($file == "sample/GBIF_Taxon.tsv") //https://eol-jira.bibalex.org/browse/TRAM-552
                {
                    //fields for GBIF taxa - we tried to limit the no. of fields due to big size of file
                    $fieldz = array("taxonID", "parentNameUsageID", "acceptedNameUsageID", "scientificName", "scientificNameAuthorship", "specificEpithet", "infraspecificEpithet", "taxonRank", "taxonomicStatus");
                    $fieldz = array("taxonID", "parentNameUsageID", "acceptedNameUsageID", "scientificName", "taxonRank", "taxonomicStatus");
                }
                elseif($file == "sample/dwh_taxa.txt") //https://eol-jira.bibalex.org/browse/TRAM-575
                {
                    $fieldz = array("taxonID", "acceptedNameUsageID", "parentNameUsageID", "scientificName", "taxonRank", "source", "taxonomicStatus");
                    $fieldz = array("taxonID", "acceptedNameUsageID", "parentNameUsageID", "scientificName", "taxonRank", "taxonomicStatus"); //worked OK
                }
                elseif($file == "something else") {}
                else $fieldz = $fields; //no criteria needed, for normal operation
                */
                
                /*
                //became default for all resources as of 29-Oct-2017 - CAN USE THIS IF YOU WANT TO LIMIT THE SIZE BUY LIMITING THE NO. OF FIELDS
                $fieldz = array();
                $proposed = array("taxonID", "acceptedNameUsageID", "parentNameUsageID", "scientificName", "taxonRank", "taxonomicStatus"); 
                foreach($proposed as $p) {
                    if(in_array($p, $fields)) $fieldz[] = $p;
                }
                */
                
                // /* Eli as of May 19, used in DH TRAM-808 - can now be the default
                $fieldz = $fields;
                // */
            }
            else {
                $rec = array();
                $cols = explode("\t", $row);
                $k = 0;
                foreach($fields as $field) {
                    $short_field = self::shorten_field($field);
                    if(in_array($field, $fieldz)) $rec[$short_field] = @$cols[$k];
                    $k++;
                }
                if($rec) { //print_r($rec); //exit("\nUsed by the tool. Using form submit.\n");
                    //originally from build_id_name_array()
                    $taxon_id = (string) $rec["tID"];
                    $this->id_name[$taxon_id]['sN'] = (string) $rec["sN"];
                    $this->id_name[$taxon_id]['pID'] = (string) $rec["pID"];
                    
                    // this is for specific resource criteria
                    if($file == "sample/GBIF_Taxon.tsv") { //https://eol-jira.bibalex.org/browse/TRAM-552
                        if($rec['tS'] != 'accepted') continue;
                    }
                    elseif($file == "sample/dwh_taxa.txt") { //https://eol-jira.bibalex.org/browse/TRAM-575
                        if($rec['tS'] != 'accepted') continue;
                    }

                    // $records[] = $rec;
                    if($i > 3 && $i <= 10) { //can check this early if we can compute for higherClassification, used a range so it will NOT check for every record but just 7 records.
                        if(!self::can_compute_higherClassification($rec)) return false;
                    }
                }
            }
        }
        return true;
    }
    private function normalize_fields($arr)
    {
        $fields = array_keys($arr);
        $k = 0;
        foreach($fields as $field) {
            $fields[$k] = self::lengthen_field($field);
            $k++;
        }
        return $fields;
    }
    public static function shorten_field($field)
    {
        $field = pathinfo($field, PATHINFO_FILENAME);
        switch ($field) {
            case "taxonID":             return "tID"; break;
            case "parentNameUsageID":   return "pID"; break;
            case "acceptedNameUsageID": return "aID"; break;
            case "scientificName":      return "sN"; break;
            case "taxonRank":           return "tR"; break;
            case "taxonomicStatus":     return "tS"; break;
            case "higherClassification":    return "hC"; break;
            case "taxonRemarks":            return "tRe"; break;
            case "source":                  return "s"; break;
            case "furtherInformationURL":   return "fIU"; break;
            case "datasetID":               return "dID"; break;
            case "canonicalName":           return "cN"; break;
            case "EOLid":                   return "Ei"; break;
            case "EOLidAnnotations":        return "EiA"; break;
            case "scientificNameAuthorship":    return "sNA"; break;
            case "scientificNameID":            return "sNI"; break;
            case "namePublishedIn":             return "nPI"; break;
            case "Landmark":                    return "L"; break;
            // where added for Brazilian Flora
            case "kingdom":      return "aK"; break;
            case "phylum":       return "aP"; break;
            case "class":        return "aC"; break;
            case "order":        return "aO"; break;
            case "family":       return "aF"; break;
            case "genus":        return "aG"; break;
            case "modified":     return "m"; break;
            // newly added: after 30Jul2025
            case "referenceID":           return "rID"; break;
            case "originalNameUsageID":   return "oID"; break;
            case "nomenclaturalStatus":   return "nS"; break;
            case "vernacularName":        return "vN"; break;
            // TreatmentBank_final
            case "references":  return "ref"; break;
            // WoRMS
            case "datasetName": return "dN"; break;
            // PaleoBiology Database
            case "nameAccordingTo": return "nAT"; break;
            // TraitBank from Zenodo
            case "infer":       return "inf"; break;
            case "exclude":     return "exc"; break;
            case "superfamily": return "aSF"; break;
            case "old_taxonKey": return "otK"; break;
            case "taxonMap": return "tM"; break;
            default: exit("\nUndefined field [$field] to shorten. Must be initialized before proceeding!\n");
        }
    }
    public static function lengthen_field($field)
    {
        switch ($field) {
            case "tID": return "taxonID"; break;
            case "pID": return "parentNameUsageID"; break;
            case "aID": return "acceptedNameUsageID"; break;
            case "sN":  return "scientificName"; break;
            case "tR":  return "taxonRank"; break;
            case "tS":  return "taxonomicStatus"; break;
            case "hC":  return "higherClassification"; break;
            case "tRe": return "taxonRemarks"; break;
            case "s":   return "source"; break;
            case "fIU": return "furtherInformationURL"; break;
            case "dID": return "datasetID"; break;
            case "cN":  return "canonicalName"; break;
            case "Ei":  return "EOLid"; break;
            case "EiA": return "EOLidAnnotations"; break;
            case "sNA": return "scientificNameAuthorship"; break;
            case "sNI": return "scientificNameID"; break;
            case "nPI": return "namePublishedIn"; break;
            case "L":   return "Landmark"; break;
            // where added for Brazilian Flora
            case "aK":  return "kingdom"; break;
            case "aP":  return "phylum"; break;
            case "aC":  return "class"; break;
            case "aO":  return "order"; break;
            case "aF":  return "family"; break;
            case "aG":  return "genus"; break;
            case "m":   return "modified"; break;
            // newly added: after 30Jul2025
            case "rID": return "referenceID"; break;
            case "oID": return "originalNameUsageID"; break;
            case "nS":  return "nomenclaturalStatus"; break;
            case "vN":  return "vernacularName"; break;
            // TreatmentBank_final
            case "ref":  return "references"; break;
            // WoRMS
            case "dN":  return "datasetName"; break;
            // PaleoBiology Database
            case "nAT":  return "nameAccordingTo"; break;
            // TraitBank from Zenodo
            case "inf":  return "infer"; break;
            case "exc":  return "exclude"; break;
            case "aSF":  return "superfamily"; break;
            case "otK":  return "old_taxonKey"; break;
            case "tM":   return "taxonMap"; break;
            default: return $field;
            // default: exit("\nUndefined field [$field] to lengthen. Must be initialized before proceeding!\n"); //don't use this
        }
    }
    //=====================================================================================================================
    //end functions for the interface tool "genHigherClass"
    //=====================================================================================================================
}
?>