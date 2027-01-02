<?php
namespace php_active_record;
/*
https://zenodo.org/api/records/23067563
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class ZenodoTraitBankAPI
{
    // Permanent column headers of TB_files/TraitBank_datasets.csv. Only change deliberately: rows are written in this order.
    const TRAITBANK_DATASETS_CSV_HEADERS = array(
        'concept_id', 'record_id', 'title', 'version', 'publication_date', 'created', 'updated',
        'doi', 'concept_doi', 'resource_type', 'access_right', 'license', 'creators',
        'related_identifiers', 'file_count', 'file_names', 'total_size_bytes',
        'record_url', 'concept_url', 'archive_url',
        'views', 'unique_views', 'downloads', 'unique_downloads', 'description',
        'keywords', 'group'); // (Dec 14, 2026) at the end, so readers by column name (GenerateCSV_NewModel, ConvertNewModel_2DwCA) aren't affected
    /* (Dec 14, 2026) the traitbank community (https://zenodo.org/communities/traitbank/) has 3 groups of records, see traitbank_group():
         'data_managers' - the Data Managers' datasets (22 as of Dec 2026): curated by hand on Zenodo; our pipeline READS them (refresh, 03 Generate TB Files)
         'special'       - Sources (references), Terms and the Reference Hierarchy: SPECIAL_DATASETS
         'from_dwca'     - taxon.tsv + trait.tsv (gzipped; Taxon.tsv + Traits.tsv before Dec 24, 2026) converted from a legacy DwCA, keyword DWCA_KEYWORD: our pipeline WRITES them
                           (process_legacy_dwca.php upload_dwcaTraits_2Zenodo); never downloaded or processed as a Data Managers' dataset */
    const SPECIAL_DATASETS = array(22776838 => 'Sources', 22776577 => 'Terms', 22776209 => 'Reference Hierarchy'); // concept IDs
    const DWCA_KEYWORD = 'TraitBank from DwCA';

    // Files in input_files/ that we update locally (e.g. ReferenceMaintenanceAPI adds references to sources.tsv).
    // A fresh Zenodo extraction/download keeps our local copy and saves Zenodo's copy beside the folder instead.
    // To take Zenodo's copy on purpose, run with param "overwrite_protected_files_YN": 1
    // (Nov 27, 2026) the master References file was renamed references.tsv -> sources.tsv, its column full_reference -> citation (Data Managers' plan).
    const PROTECTED_INPUT_FILES = array('22776838' => array('sources.tsv')); // 22776838 = References (Sources)
    // Zenodo files with an old name: renamed right after a download, so our tools only see the new name.
    // e.g. References versions published before Nov 27, 2026 have references.tsv (no header row), now sources.tsv.
    // (Dec 24, 2026) the Data Managers' convention for NEW versions on Zenodo (old versions stay as they are):
    //   - every file we upload is gzipped (one .gz each, "gzip -n -9"); a record with several data files also gets checksums.sha256
    //     (SHA-256 of the unzipped files). See prepare_zenodo_upload_files(). (Was: only when a file was 40 MB or more, GZIP_THRESHOLD_MB.)
    //   - file names are lower case and singular: taxon.tsv.gz, trait.tsv.gz, occurrence.tsv.gz, source.tsv.gz, term.tsv.gz
    //     (and hierarchy.tsv.gz, which we only compare, compare_local_DH_to_zenodo()). Our generated files have these names locally too
    //     (taxon.tsv, trait.tsv, occurrence.tsv); the 2 masters keep their local names (sources.tsv, terms_1.0.tsv), see ZIPPED_ZENODO_FILES.
    //   Readers accept both: get_generic_file_path() (aliases, case ignored) and find_data_file().
    const RENAMED_ZENODO_FILES = array('22776838' => array('references.tsv' => 'sources.tsv'));
    // (Dec 7, 2026) Zenodo files kept zipped: our local file is uploaded as <name>.zip (the plain file is removed from the new version),
    // and a downloaded <name>.zip is unzipped right away to <name>, so our tools only ever see the plain file, e.g. sources.tsv.
    // (Dec 9, 2026) 23073330 Botany Literature: its 2 files are 58 MB plain, about 5 MB zipped (the plain upload kept failing on a slow connection).
    // (Dec 11, 2026) the master sources.tsv is gzipped, as sources.tsv.gz (Data Managers' plan: one .gz per file, see Dec10_note_to_DM_Zenodo_gz_checksums.md).
    // The FIRST name listed for a file is how it is uploaded; the others are still read, for older versions (records up to 25065049 have sources.tsv.zip).
    // A .gz is made by make_gz_of_file(), a .zip by make_zip_of_file(): both give the same bytes for the same content.
    // (Dec 24, 2026) the new names (see above): our master sources.tsv is uploaded as source.tsv.gz, our terms_1.0.tsv as term.tsv.gz.
    const ZIPPED_ZENODO_FILES = array('22776838' => array('source.tsv.gz' => 'sources.tsv', 'sources.tsv.gz' => 'sources.tsv', 'sources.tsv.zip' => 'sources.tsv'),
                                      '22776577' => array('term.tsv.gz' => 'terms_1.0.tsv'),
                                      '23073330' => array('taxon.txt.zip' => 'taxon.txt', 'traits.tsv.zip' => 'traits.tsv'));
    const GITHUB_MASTER_NAME = 'source.tsv.gz'; // (Dec 24, 2026; was sources.tsv.gz) the master's name in the GitHub repo, as on Zenodo

    // Local working copy of the GitHub repo EOL/unmappable_reference_identifiers. Each time our unmappable_identifiers.tsv or our
    // master sources.tsv changes, it is copied here by copy_to_github_folder() (the master gzipped, as sources.tsv.gz, since Dec 11, 2026).
    const GITHUB_COPY_FOLDER = '/Volumes/Crucial_2TB/Desktop_Main/GitHub/unmappable_reference_identifiers/';

    public $last_upload_status = ''; // set by upload_new_version_to_zenodo(): draft, published, dry_run, unchanged or error
    // (Dec 21, 2026) a new-version draft Zenodo has just made can be slow to show: it is looked for (or asked for) up to ZENODO_DRAFT_TRIES
    // times, $zenodo_wait_seconds apart (about 2 minutes in all). Tests can set $zenodo_wait_seconds to 0.
    const ZENODO_DRAFT_TRIES = 12;
    public $zenodo_wait_seconds = 10;
    // (Dec 21, 2026) the latest-version lookup (get_zenodo_info_using_conceptID()) is tried up to ZENODO_LOOKUP_TRIES times, waiting
    // 1x, 2x, 3x $zenodo_wait_seconds in between (10, 20, 30 s): Zenodo can answer 504 for a moment (Botany Literature's upload, Dec 21).
    const ZENODO_LOOKUP_TRIES = 4;
    function zenodo_record_links($record_id, $concept_id = '')
    {   /* (Dec 21, 2026) clickable links to a published record, for the end of a publish run, e.g.
             This version on Zenodo:     https://zenodo.org/records/25490000
             Always the latest version:  https://doi.org/10.5281/zenodo.23073330   (the concept DOI: zenodo.org only)
           Each URL alone at the end of its line: Jenkins' console makes a URL a link when spaces or the line's end are around it and it
           doesn't end with punctuation (hudson.console.UrlAnnotator: \b(http|https|file|ftp)://[^\s<>]+[^\s<>,\.:"'()\[\]=]). */
        $domain = rtrim($this->api['domain'] ?? 'https://zenodo.org', '/');
        $out = "  This version on Zenodo:     $domain/records/$record_id\n";
        if ((string) $concept_id !== '' && $domain === 'https://zenodo.org') $out .= "  Always the latest version:  https://doi.org/10.5281/zenodo.$concept_id\n";
        return $out;
    }

    function __construct($folder = null, $query = null)
    {
        $this->download_options = array(
            'resource_id'        => 'zenodo',  //resource_id here is just a folder name in cache
            'expire_seconds'     => 60*60*24*1, //maybe 1 day to expire
            'download_wait_time' => 1000000, 'timeout' => 60*3, 'download_attempts' => 1, 'delay_in_minutes' => 0.5);
        $this->api['domain'] = 'https://zenodo.org';

        // $this->main_datasets = array('Terms' => 22776577, 'References' => 22776838, 'DH' => 22776209);

    }
    function do_zenodo_stuff($concept_id)
    {
        // print_r($this->param); //exit("\nelix 3\n");
        // Step 1: get latest Zenodo record info (cached) using the concept ID
        if(!($arr = $this->get_zenodo_info_using_conceptID($concept_id))) exit("\nERROR: Cannot get Zenodo info.\n");
        print_r($arr);
        $folder_name = $this->get_dataset_folder_name($concept_id, $arr['title']);
        // Step 2, 1st option: download the latest version's zip archive to TB_files/[concept_id].zip
        if($arr['archive_url'] && ($zip_file = $this->download_zenodo_zip_file($arr['archive_url'], $concept_id))) {
            // Step 3: extract to TB_files/[concept_id]_[abbreviated title]/input_files/ e.g. 23067562_Bioc_and_Natu_Prod/input_files/
            //         -- only after a fresh download, or if input_files/ is missing or empty (e.g. it was deleted manually)
            $input_dir = dirname($zip_file) . "/$folder_name/input_files/";
            if($this->zip_freshly_downloaded || !is_dir($input_dir) || count(scandir($input_dir)) <= 2) {
                if(!($this->input_dir = $this->unzip_zenodo_zip_file($zip_file, $folder_name))) exit("\nERROR: Cannot extract Zenodo zip file.\n");
                $this->add_missing_header_rows($concept_id, $this->input_dir);
            }
            else {
                echo "No fresh download, will use existing extracted files.\n";
                $this->input_dir = $input_dir;
            }
        }
        // Step 2, 2nd option: no archive_url (or its download failed), download the record's files individually
        //         straight to TB_files/[concept_id]_[abbreviated title]/input_files/
        elseif($arr['files']) {
            echo "No usable Zenodo archive URL, will download the files individually.\n";
            if(!($this->input_dir = $this->download_zenodo_files_individually($arr, $concept_id, $folder_name))) exit("\nERROR: Cannot download Zenodo files individually.\n");
            if($this->files_freshly_downloaded) $this->add_missing_header_rows($concept_id, $this->input_dir);
        }
        else exit("\nERROR: Zenodo record has no archive URL and no files.\n");
        echo "\nInput files folder: $this->input_dir\n";
        // (Dec 23, 2026) a Data Managers' dataset: its input_files_orig/ (their original files) is saved or refreshed when needed, see there
        $this->save_orig_input_files($concept_id, $folder_name, $arr);
    }
    function get_zenodo_info_using_conceptID($conceptId, $expire_seconds = null)
    {   // $expire_seconds: null = use download_options, int = cache lifetime in seconds (0 = always re-fetch), false = cache never expires
        // fallbacks: child classes (e.g. GenerateCSV_NewModel) may not call this class' constructor
        // print_r($this->param); exit("\nthis param\n");
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        if ($expire_seconds === null) {
            // redownload_zip_file_YN = 1 or true: get fresh record info from Zenodo (expire_seconds = 0), once per concept ID per run;
            // later calls in the same run (e.g. from get_generic_file_path()) use the just-refreshed cache.
            // The files are then downloaded only if Zenodo's latest version differs from ours (see download_zenodo_zip_file())
            if (!empty($this->param['redownload_zip_file_YN']) && !isset($this->zenodo_info_refreshed[$conceptId])) {
                $expire_seconds = 0;
                $this->zenodo_info_refreshed[$conceptId] = true;
            }
            else $expire_seconds = $this->download_options['expire_seconds'] ?? 60*60*24*1;
        }

        $options = array(
            'resource_id'       => 'zenodo', // cache goes to: DOC_ROOT . $GLOBALS['MAIN_CACHE_PATH'] . 'zenodo/'
            'expire_seconds'    => $expire_seconds,
            'timeout'           => $this->download_options['timeout'] ?? 60*3,
            'download_attempts' => 1,
            'download_wait_time' => 5000000, //5 seconds
            'user_agent'        => 'EOL-Zenodo-connector/1.0', // Zenodo returns HTTP 403 when User-Agent is empty
            'validation_regex'  => '"conceptrecid"'); // only use cache if it is a real Zenodo record JSON
        // (Dec 21, 2026) tried again when it fails, e.g. Zenodo's "504 Gateway Timeout" for a moment: it stopped Botany Literature's
        // upload at its first request. One attempt each (download_attempts 1: get_remote_file() would wait after every answer, also a good one).
        $tries = self::ZENODO_LOOKUP_TRIES; $wait = $this->zenodo_wait_seconds ?? 10;
        for ($try = 1; $try <= $tries; $try++) {
            $body = Functions::lookup_with_cache("{$domain}/api/records/{$conceptId}/versions/latest", $options);
            if ($body || $try == $tries) break;
            echo "Zenodo didn't answer for conceptID [$conceptId] (try $try of $tries): asking again in " . ($wait * $try) . " s...\n";
            if ($wait) sleep($wait * $try);
        }

        if (!$body) {
            echo "Request failed for conceptID [$conceptId]" . ($tries > 1 ? " ($tries tries)" : '') . "\n";
            return false;
        }

        $rec = json_decode($body, true);
        if (!is_array($rec)) {
            echo "Invalid JSON response for conceptID [$conceptId]\n";
            return false;
        }

        // A. Zip of all files in the record (generated by Zenodo)
        $archiveUrl = $rec["links"]["archive"] ?? null;

        // B. Any uploaded .zip files (e.g. GitHub release archives)
        $zipFiles = [];
        foreach ($rec["files"] ?? [] as $f) {
            if (str_ends_with($f["key"], ".zip")) {
                $zipFiles[] = $f["links"]["self"];
            }
        }

        // C. All files of the record, for downloading individually when there is no archive URL
        $files = [];
        foreach ($rec["files"] ?? [] as $f) {
            if (empty($f["key"]) || empty($f["links"]["self"])) continue;
            $files[] = array(
                'key'      => $f["key"],                 // e.g. traits.tsv
                'url'      => $f["links"]["self"],       // e.g. https://zenodo.org/api/records/23067563/files/traits.tsv/content
                'size'     => $f["size"] ?? null,
                'checksum' => $f["checksum"] ?? null);   // e.g. md5:0f1e...
        }

        return array(
            'id'          => $rec['id'],
            'title'       => $rec['metadata']['title'] ?? '',
            'version'     => $rec['metadata']['version'] ?? null,
            'publication_date' => $rec['metadata']['publication_date'] ?? '', // (Dec 21, 2026) e.g. 2026-12-16, for messages
            'description' => (string) ($rec['metadata']['description'] ?? ''),            // (Dec 23, 2026) for save_orig_input_files(): whose version
            'keywords'    => array_values((array) ($rec['metadata']['keywords'] ?? array())), //   it is, and which group (traitbank_group())
            'archive_url' => $archiveUrl,
            'zip_files'   => $zipFiles,
            'files'       => $files);
    }
    function get_zenodo_title_using_conceptID($conceptId, $expire_seconds = null)
    {   // returns the title of the latest version of the Zenodo record, or false on failure
        // $expire_seconds: same as in get_zenodo_info_using_conceptID(); shares its cached API response
        if (!($arr = $this->get_zenodo_info_using_conceptID($conceptId, $expire_seconds))) return false;
        return $arr['title'];
    }
    protected function zenodo_record_by_id($record_id)
    {   // (Dec 22, 2026) a published Zenodo record (the API's JSON as an array), or false. Cached: what we read (its files, and the
        // "auto uploaded by" line that says whose version it is) doesn't change once it is published. Tried again as get_zenodo_info_using_conceptID().
        // (Dec 23, 2026) moved here from GenerateTB_Files_Functions, so save_orig_input_files() uses it too
        $options = array('resource_id' => 'zenodo', 'expire_seconds' => false, 'timeout' => 180, 'download_attempts' => 1, 'download_wait_time' => 5000000,
                         'user_agent' => 'EOL-Zenodo-connector/1.0', 'validation_regex' => '"conceptrecid"');
        $tries = self::ZENODO_LOOKUP_TRIES; $wait = $this->zenodo_wait_seconds ?? 10; $body = false;
        for($try = 1; $try <= $tries; $try++) {
            if($body = Functions::lookup_with_cache("https://zenodo.org/api/records/" . rawurlencode((string) $record_id), $options)) break;
            if($try < $tries && $wait) sleep($wait * $try);
        }
        $rec = $body ? json_decode($body, true) : null;
        return (is_array($rec) && isset($rec['id'])) ? $rec : false;
    }
    function dm_original_record($arr)
    {   /* (Dec 23, 2026) the Data Managers' record behind Zenodo's latest version ($arr from get_zenodo_info_using_conceptID()), or false:
           the latest version itself, unless it is ours (version_is_ours()); then the record ours was converted from, from its description,
           e.g. "Taxon.tsv and Traits.tsv converted from record: 24757470." (the last such line, as with the last "auto uploaded by" line). */
        $id = (string) $arr['id'];
        if (!self::version_is_ours((string) ($arr['description'] ?? ''), $id)) return $id;
        $desc = html_entity_decode(strip_tags((string) $arr['description']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match_all('/converted from record:\s*(\d+)/', $desc, $m)) return end($m[1]);
        echo "WARNING: record $id is our own version, and its description doesn't say which record it was converted from\n";
        return false;
    }
    function save_orig_input_files($concept_id, $folder_name, $arr, $dry_run = false)
    {   /* (Dec 23, 2026) keeps TB_files/<folder>/input_files_orig/ beside input_files/: the Data Managers' original files of their latest version.
           input_files/ holds Zenodo's latest version, which is ours once we upload a processed version; input_files_orig/ always holds theirs:
           - the record: dm_original_record() (the latest version, or, when that is ours, the record ours was converted from);
           - each file of that record, byte for byte Zenodo's (MD5-checked): copied from input_files/ when the same file is there, else downloaded;
             a .zip or .gz is unzipped, as input_files/ gets it, e.g. Botany Literature's taxon.txt.zip -> taxon.txt;
           - TB_files/<concept_id>.orig_record_id names that record. Same record and the files are there: nothing is done (no download).
           Only the Data Managers' datasets in TB_files/ (traitbank_group() 'data_managers'): not Terms, Sources, the hierarchy, the
           "TraitBank from DwCA" records, nor the legacy DwCAs (Legacy_DwCA_files/).
           Never deleted: a new version of theirs replaces it only once all its files are in input_files_orig.tmp/. On any failure the old
           one is kept, with a WARNING, and the next run tries again. Never exits, so the convert goes on.
           Called by do_zenodo_stuff() (every download path), and for all 22 by save_orig_input_files_all().
           Returns 'skipped', 'up to date', 'saved', 'would save' (dry run) or 'failed'. */
        if (($this->zenodo_folder ?? 'TB_files') !== 'TB_files' || self::traitbank_group($concept_id, $arr['keywords'] ?? array()) !== 'data_managers') return 'skipped';
        $dir   = $this->zenodo_local_dir();
        $base  = $dir . $folder_name;
        $orig  = "$base/input_files_orig";
        $stamp = $dir . "$concept_id.orig_record_id";
        $label = "[$folder_name/input_files_orig/]";
        if (!($dm = $this->dm_original_record($arr))) { echo "WARNING: $label not saved or refreshed: cannot tell the Data Managers' record\n"; return 'failed'; }
        $have = is_file($stamp) ? trim((string) file_get_contents($stamp)) : '';
        if ($have === $dm && is_dir($orig) && (glob("$orig/*") ?: array())) {
            echo "$label up to date: the Data Managers' record $dm\n";
            return 'up to date';
        }
        // the record's files: from $arr when the latest version is theirs, else read from Zenodo
        $files = array();
        if ($dm === (string) $arr['id']) $files = (array) $arr['files'];
        elseif ($rec = $this->zenodo_record_by_id($dm)) {
            foreach ((array) @$rec['files'] as $f) {
                if (!empty($f['key']) && !empty($f['links']['self'])) $files[] = array('key' => $f['key'], 'url' => $f['links']['self'], 'size' => $f['size'] ?? null, 'checksum' => $f['checksum'] ?? null);
            }
        }
        if (!$files) { echo "WARNING: $label not saved or refreshed: cannot read the files of the Data Managers' record $dm from Zenodo\n"; return 'failed'; }
        $why = $have !== '' ? "it had record $have" : (is_dir($orig) ? "it has no record stamp" : "not saved yet");
        echo "$label saving the Data Managers' record $dm" . ($dm === (string) $arr['id'] ? '' : " (Zenodo's latest, record {$arr['id']}, is ours, converted from it)") . " - $why" . ($dry_run ? ' (dry run, nothing is written)' : '') . "\n";

        $tmp  = "$base/input_files_orig.tmp";
        $fail = function($msg) use ($tmp, $label) {
            if (is_dir($tmp)) recursive_rmdir($tmp);
            echo "WARNING: $label not saved or refreshed" . (is_dir(substr($tmp, 0, -4)) ? ", the old one is kept" : '') . ": $msg. The next run tries again.\n";
            return 'failed';
        };
        if (!$dry_run) {
            if (is_dir($tmp)) recursive_rmdir($tmp); // left by an interrupted run
            if (!@mkdir($tmp, 0775, true)) return $fail("cannot make [$tmp]");
        }
        foreach ($files as $f) {
            $key   = basename($f['key']); // basename(): never write outside the folder
            $md5   = preg_match('/^md5:([0-9a-f]{32})$/i', (string) $f['checksum'], $mm) ? strtolower($mm[1]) : '';
            $local = "$base/input_files/" . $key;
            $copy  = $md5 !== '' && is_file($local) && md5_file($local) === $md5; // the same file (on the Mac, is_file() ignores case: the MD5 decides)
            $plain = preg_match('/\.(zip|gz)$/i', $key) ? (self::ZIPPED_ZENODO_FILES[(string) $concept_id][$key] ?? preg_replace('/\.(zip|gz)$/i', '', $key)) : null;
            $what  = "  [$key] " . number_format((float) $f['size']) . " bytes: " . ($copy ? "copied from input_files/" : "downloaded") . ($plain ? ", unzipped to [$plain]" : '');
            if ($dry_run) { echo "$what\n"; continue; }
            $dest = "$tmp/$key";
            if ($copy) { if (!copy($local, $dest)) return $fail("cannot copy [$local]"); }
            elseif (!$this->download_url_to_file($f['url'], $dest)) return $fail("cannot download [$key] of record $dm");
            else $what .= " (compressed transfer: " . number_format((float) @$this->last_download['bytes_transferred']) . " bytes in " . @$this->last_download['seconds'] . " s)"; // curl --compressed, see download_url_to_file_once()
            if ($md5 !== '' && md5_file($dest) !== $md5) return $fail("[$key] doesn't have Zenodo's MD5 ($md5)");
            if ($plain) {
                if (!self::decompress_file($dest, $plain, "$tmp/$plain", $key)) return $fail("cannot unzip [$key]");
                unlink($dest);
                chmod("$tmp/$plain", 0644);
            }
            else chmod($dest, 0644);
            echo "$what" . ($md5 !== '' ? " (MD5 checked)" : " (Zenodo gives no MD5)") . "\n";
        }
        if ($dry_run) return 'would save';
        // swap: the old folder goes only after the new one is complete
        $old = "$base/input_files_orig.old";
        if (is_dir($old)) recursive_rmdir($old);
        if (is_dir($orig) && !rename($orig, $old)) return $fail("cannot move the old folder aside");
        if (!rename($tmp, $orig)) { if (is_dir($old)) rename($old, $orig); return $fail("cannot rename [$tmp]"); }
        if (is_dir($old)) recursive_rmdir($old);
        if (@file_put_contents($stamp, $dm) === false) echo "WARNING: cannot write [$stamp]: the next run saves $label again\n";
        echo "$label saved: the Data Managers' record $dm, " . count($files) . " file(s)\n";
        return 'saved';
    }
    function save_orig_input_files_all($only = '', $dry_run = false)
    {   /* (Dec 23, 2026) save_orig_input_files() for every Data Managers' dataset of the traitbank community (group 'data_managers' of
           TB_files/TraitBank_datasets.csv, made fresh), or only those in $only (concept IDs, comma-separated). input_files/ is not touched.
           php generate_csv_new_model.php _ '{"task": "save_orig_input_files"}'  [+ "only": "23073097,23066982"] [+ "dry_run_YN": 1]
           Returns array(result => [labels]), or false. */
        if (!($csv = $this->generate_Zenodo_TraitBank_datasets_inCSV())) { echo "ERROR: Cannot get the TraitBank datasets list from Zenodo\n"; return false; }
        $only = array_filter(preg_split('/\s*,\s*/', trim(implode(',', (array) $only))), 'strlen');
        $datasets = array();
        $fh = fopen($csv, "r");
        $fields = fgetcsv($fh, 0, ',', '"', '');
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $rec = array_combine($fields, array_pad($row, count($fields), ''));
            if (($rec['group'] ?? '') !== 'data_managers') continue;
            if ($only && !in_array((string) $rec['concept_id'], $only, true)) continue;
            $datasets[(string) $rec['concept_id']] = $rec['title'];
        }
        fclose($fh);
        if ($missing = array_diff($only, array_keys($datasets))) { echo "ERROR: Not a Data Managers' dataset of the traitbank community: [" . implode("], [", $missing) . "]. Nothing was saved.\n"; return false; }
        echo "\nData Managers' datasets: " . count($datasets) . ($dry_run ? " (dry run, nothing is written)" : '') . "\n";
        $ret = array();
        foreach ($datasets as $concept_id => $title) {
            echo "\n--- [$concept_id $title] ---\n";
            if (!($arr = $this->get_zenodo_info_using_conceptID($concept_id, 0))) { $ret['failed'][] = "$concept_id $title"; continue; } // fresh
            $res = $this->save_orig_input_files($concept_id, $this->get_dataset_folder_name($concept_id, $arr['title']), $arr, $dry_run);
            $ret[$res][] = "$concept_id $title";
        }
        echo "\nSummary of input_files_orig/:\n";
        foreach ($ret as $res => $labels) echo "  $res: " . count($labels) . ($res === 'up to date' ? '' : "  [" . implode("], [", $labels) . "]") . "\n";
        return $ret;
    }
    function zenodo_local_dir()
    {   // the folder where Zenodo downloads go: [CONTENT_RESOURCE_LOCAL_PATH]/TB_files/ by default.
        // A child class can set $this->zenodo_folder, e.g. LegacyDwCAMaintenanceAPI -> Legacy_DwCA_files/
        // (?? fallback: some child classes, e.g. GenerateCSV_NewModel, don't call this class' constructor)
        return rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . '/' . ($this->zenodo_folder ?? 'TB_files') . '/';
    }
    function download_zenodo_zip_file($archive_url, $concept_id)
    {   // e.g. https://zenodo.org/api/records/23067563/files-archive -> TB_files/23067562.zip (named by concept ID)
        // TB_files/23067562.record_id stores the record ID (version) of the downloaded zip, to detect new versions
        if (!preg_match('#/records/(\d+)/files-archive#', (string) $archive_url, $m)) {
            echo "Invalid Zenodo archive URL [$archive_url]\n";
            return false;
        }
        $record_id   = $m[1];
        $filename    = "{$concept_id}.zip";
        $dir         = $this->zenodo_local_dir(); // TB_files/, or e.g. Legacy_DwCA_files/ (see zenodo_local_dir())
        $dest        = $dir . $filename;
        $record_file = $dir . "{$concept_id}.record_id";

        // downloads only if Zenodo's latest version differs from ours (or we have no zip): the same version is never downloaded again,
        // even with redownload_zip_file_YN = 1 -- that param makes get_zenodo_info_using_conceptID() get Zenodo's latest version fresh
        // (not from the 1-day cache), so a new version is never missed
        $this->zip_freshly_downloaded = false; // set to true only after a successful download below
        if (is_file($dest) && filesize($dest) > 0) {
            $local_record_id = is_file($record_file) ? trim(file_get_contents($record_file)) : '';
            if ($local_record_id !== $record_id) {
                echo "New version on Zenodo [record $record_id, local was " . ($local_record_id ?: 'unknown') . "], re-downloading [$filename]\n";
            }
            else {
                echo "Zip file already exists [$filename] (record $record_id), same version as Zenodo's latest: no download"
                   . (!empty($this->param['redownload_zip_file_YN']) ? " (redownload_zip_file_YN ignored)" : '') . "\n";
                return $dest;
            }
        }
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            echo "Cannot create folder [$dir]\n";
            return false;
        }

        if (!$this->download_url_to_file($archive_url, $dest)) return false;
        file_put_contents($record_file, $record_id);
        $this->zip_freshly_downloaded = true;
        echo "Downloaded zip file [$filename] (record $record_id)\n";
        return $dest;
    }
    function download_zenodo_files_individually($arr, $concept_id, $folder_name)
    {   // 2nd option, when Zenodo gives no archive_url: download each file of the record ($arr from get_zenodo_info_using_conceptID())
        // e.g. https://zenodo.org/api/records/23067563/files/traits.tsv/content -> TB_files/23067562_Bioc_and_Natu_Prod/input_files/traits.tsv
        // TB_files/23067562.record_id stores the record ID (version) of the downloaded files, to detect new versions
        $record_id   = (string) $arr['id'];
        $dir         = $this->zenodo_local_dir();
        $dest_dir    = $dir . "$folder_name/input_files/";
        $record_file = $dir . "{$concept_id}.record_id";

        // skip downloading if same version and all files are already there (non-empty), even with redownload_zip_file_YN = 1
        // (that param only makes sure Zenodo's latest version is fetched fresh, see get_zenodo_info_using_conceptID())
        // -- not compared to Zenodo's size: add_missing_header_rows() may have added a header row since;
        //    partial downloads never get the real name anyway (.part file in download_url_to_file())
        $this->files_freshly_downloaded = false; // set to true only after a successful download below
        $local_record_id = is_file($record_file) ? trim(file_get_contents($record_file)) : '';
        $complete = true;
        foreach ($arr['files'] as $f) {
            $file = $dest_dir . $this->local_zenodo_file_name($concept_id, basename($f['key'])); // e.g. Zenodo's references.tsv is our sources.tsv
            if (!is_file($file) || filesize($file) == 0) { $complete = false; break; }
        }
        if ($local_record_id !== $record_id) {
            echo "New version on Zenodo [record $record_id, local was " . ($local_record_id ?: 'unknown') . "], downloading files individually\n";
        }
        elseif ($complete) {
            echo "Files already exist in [$folder_name/input_files/] (record $record_id), same version as Zenodo's latest: no download"
               . (!empty($this->param['redownload_zip_file_YN']) ? " (redownload_zip_file_YN ignored)" : '') . "\n";
            return $dest_dir;
        }
        else echo "Same version as Zenodo's latest (record $record_id), but some files are missing or empty: downloading again\n";
        $saved = $this->set_aside_protected_files($concept_id, $dest_dir);
        $ret = $this->download_zenodo_files_fresh($arr, $folder_name, $dest_dir, $record_file, $record_id);
        if ($ret) $this->unzip_zipped_zenodo_files($concept_id, $dest_dir); // (Dec 7, 2026) e.g. sources.tsv.zip -> sources.tsv
        if ($ret && !$this->unzip_gz_data_files($dest_dir)) { // (Dec 21, 2026) e.g. our processed Traits.tsv.gz -> Traits.tsv
            @unlink($record_file); // so the next run downloads this version again
            echo "ERROR: Not every gzipped file of record $record_id could be used; it is downloaded again next time\n";
            $ret = false;
        }
        $this->rename_old_zenodo_files($concept_id, $dest_dir);
        $this->restore_protected_files($saved, $dest_dir, $concept_id); // also after a failed download
        return $ret;
    }
    function local_zenodo_file_name($concept_id, $filename)
    {   // our name for a Zenodo file, e.g. (22776838, 'references.tsv') -> 'sources.tsv'; other files keep their name
        // (Dec 7, 2026) also a zipped file: (22776838, 'sources.tsv.zip') -> 'sources.tsv'
        // (Dec 21, 2026) and any gzipped data file, e.g. our processed (23073232, 'Traits.tsv.gz') -> 'Traits.tsv' (see unzip_gz_data_files())
        $name = self::RENAMED_ZENODO_FILES[(string) $concept_id][$filename] ?? self::ZIPPED_ZENODO_FILES[(string) $concept_id][$filename] ?? $filename;
        return preg_match('/^(.+\.(?:tsv|txt))\.gz$/i', $name, $m) ? $m[1] : $name;
    }
    static function find_file_ci($dir, $name)
    {   /* (Dec 21, 2026) the real name of the file $name in folder $dir, ignoring case: 'taxon.tsv' finds 'Taxon.tsv' (our processed files are
           capitalized, the Data Managers' are lower case). The exact name wins; else the first match (sorted). null if none.
           Gives the same answer on eol-archive (Linux, case-sensitive) as on the Mac (whose disk ignores case). */
        $hit = null;
        foreach (@scandir(rtrim($dir, '/')) ?: array() as $f) { // @: the folder may not exist yet
            if (strcasecmp($f, $name) !== 0 || !is_file(rtrim($dir, '/') . "/$f")) continue;
            if ($f === $name) return $f;
            if ($hit === null) $hit = $f;
        }
        return $hit;
    }
    // (Dec 24, 2026) the new names are singular (trait.tsv, ...); the older ones plural (traits.tsv, Traits.tsv, ...): readers accept both
    const NAME_ALIASES = array('occurrence' => 'occurrences', 'trait' => 'traits', 'source' => 'sources', 'term' => 'terms');
    static function name_aliases($basename)
    {   /* (Dec 24, 2026) a file's base name and its other form (singular <-> plural), the given one first, e.g. 'Traits' -> ['Traits', 'trait'],
           'occurrence' -> ['occurrence', 'occurrences'], 'taxon' -> ['taxon']. The other form is lower case (find_file_ci() ignores case). */
        $low = strtolower((string) $basename);
        foreach (self::NAME_ALIASES as $one => $many) {
            if ($low === $one)  return array($basename, $many);
            if ($low === $many) return array($basename, $one);
        }
        return array($basename);
    }
    static function find_data_file($dir, $kind)
    {   /* (Dec 24, 2026) the real name of a dataset's data file in $dir, $kind 'taxon', 'trait' or 'occurrence': [kind].tsv (the new name),
           else [kind]s.tsv, case ignored. E.g. 'trait' finds trait.tsv, or Traits.tsv in a folder processed before Dec 24, 2026. null if none. */
        foreach (array("$kind.tsv", "{$kind}s.tsv") as $name) if (($f = self::find_file_ci($dir, $name)) !== null) return $f;
        return null;
    }
    static function zenodo_upload_name($name)
    {   /* (Dec 24, 2026) a local file's name on Zenodo by the new convention: lower case, singular, gzipped, e.g. 'Traits.tsv' -> 'trait.tsv.gz',
           'occurrences.txt' -> 'occurrence.txt.gz', 'terms_1.0.tsv' -> 'term.tsv.gz', 'taxon.tsv' -> 'taxon.tsv.gz' (the extension is kept). */
        $name = strtolower(basename((string) $name));
        if (str_ends_with($name, '.gz')) $name = substr($name, 0, -3);
        if (!preg_match('/^(.+?)(\.[a-z0-9]+)$/', $name, $m)) return "$name.gz";
        $stem = preg_replace('/_\d+(?:\.\d+)*$/', '', $m[1]); // a version: terms_1.0 -> terms
        foreach (self::NAME_ALIASES as $one => $many) if ($stem === $many) $stem = $one;
        return $stem . $m[2] . '.gz';
    }
    private function unzip_gz_data_files($dest_dir)
    {   /* (Dec 21, 2026) right after a download/extraction: each <name>.tsv.gz / <name>.txt.gz left in $dest_dir -> <name>.tsv|.txt, and the .gz
           is deleted. E.g. a dataset whose latest version is one we uploaded gzipped (Taxon.tsv.gz, Traits.tsv.gz, checksums.sha256, see
           prepare_zenodo_upload_files()). When checksums.sha256 lists the file, its SHA-256 is compared with the unzipped file.
           (Dec 24, 2026) A different SHA-256 is a WARNING, not an error: the file is used. The .gz is known to be intact (each download is
           checked: Zenodo's MD5, or a record zip's own check; and gzdecode() checks the gzip's CRC and size), so the list is out of date: e.g. the Data Managers
           changed taxon.tsv in a new version and kept the checksums.sha256 of ours. Was: the file was deleted and the run stopped.
           The files of ZIPPED_ZENODO_FILES (Sources, Botany Literature) are done before, by unzip_zipped_zenodo_files().
           Returns false if a file can't be unzipped (its .gz is kept), else true. */
        $sums = array();
        if (is_file($dest_dir . 'checksums.sha256')) {
            foreach (file($dest_dir . 'checksums.sha256', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (preg_match('/^([0-9a-f]{64})\s+\*?(.+)$/i', trim($line), $m)) $sums[trim($m[2])] = strtolower($m[1]);
            }
        }
        $ok = true;
        foreach (@scandir($dest_dir) ?: array() as $gz) {
            if (!preg_match('/^(.+\.(?:tsv|txt))\.gz$/i', $gz, $m) || !is_file($dest_dir . $gz)) continue;
            $name = $m[1];
            if (is_file($dest_dir . $name)) echo "NOTE: Zenodo's version has both [$gz] and [$name]: [$gz] is used\n";
            if (!self::extract_gz_file($dest_dir . $gz, $dest_dir . $name)) { echo "ERROR: Cannot unzip Zenodo's [$gz]\n"; $ok = false; continue; }
            $stale = isset($sums[$name]) && hash_file('sha256', $dest_dir . $name) !== $sums[$name]; // (Dec 24, 2026) see the doc above
            chmod($dest_dir . $name, 0644);
            unlink($dest_dir . $gz);
            echo "Zenodo's [$gz] unzipped to [$name]" . (isset($sums[$name]) && !$stale ? " (SHA-256 checked with checksums.sha256)" : '') . "\n";
            if ($stale) echo "WARNING: [$name] isn't the file listed in Zenodo's checksums.sha256 (another SHA-256): that list is out of date, e.g. the file was "
                           . "changed after the list was made. [$name] is used: [$gz] is intact (its download and its gzip check both passed).\n";
        }
        return $ok;
    }
    static function history_dir($kind)
    {   /* (Dec 8, 2026) the folder for the history and report files of a References Maintenance file, e.g.
           'sources' -> resources/sources_history/ (master backups, compare reports, dm_result, replaced citations, Zenodo sync logs, ...)
           'unmappable' -> resources/unmappable_history/ (backups and records of unmappable_identifiers.tsv)
           Created when missing; writable by both the web and the Jenkins containers. */
        $dir = CONTENT_RESOURCE_LOCAL_PATH . "{$kind}_history/";
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); @chmod($dir, 0777); }
        return $dir;
    }
    function zipped_zenodo_name($concept_id, $filename)
    {   // (Dec 7, 2026) the name of the zip our local file is uploaded as, e.g. (22776838, 'sources.tsv') -> 'source.tsv.gz' (Dec 24, 2026; sources.tsv.gz from Dec 11, a .zip before); null if not zipped
        $zip = array_search($filename, self::ZIPPED_ZENODO_FILES[(string) $concept_id] ?? array(), true); // the first one listed
        return $zip === false ? null : $zip;
    }
    function zipped_zenodo_names($concept_id, $filename)
    {   // (Dec 11, 2026) every compressed name of our local file on Zenodo, the upload name first, e.g. (22776838, 'sources.tsv') -> ['source.tsv.gz', 'sources.tsv.gz', 'sources.tsv.zip']
        return array_keys(self::ZIPPED_ZENODO_FILES[(string) $concept_id] ?? array(), $filename, true);
    }
    static function compress_file($file, $dest, $entry_name = null)
    {   // (Dec 11, 2026) $file -> $dest, as a .gz or a .zip by $dest's extension. Returns true, or false.
        return str_ends_with($dest, '.gz') ? self::make_gz_of_file($file, $dest) : self::make_zip_of_file($file, $dest, $entry_name);
    }
    static function decompress_file($comp_file, $entry_name, $dest, $comp_name = null)
    {   // (Dec 11, 2026) a .gz or a .zip ($comp_name's extension, default $comp_file's) -> $dest. For a .zip, the file $entry_name inside it. Returns true, or false.
        return str_ends_with($comp_name ?? $comp_file, '.gz') ? self::extract_gz_file($comp_file, $dest) : self::extract_file_from_zip($comp_file, $entry_name, $dest);
    }
    static function make_gz_of_file($file, $gz_file)
    {   /* (Dec 11, 2026) $file -> $gz_file, gzipped. Returns true, or false.
           gzencode() writes no file name and no time stamp (like "gzip -n"), so the same content always gives the same .gz (same md5) and an
           unchanged file is seen as unchanged on Zenodo. Level 9, as copy_to_github_folder(): the master's .gz on Zenodo is the same file as in the GitHub repo.
           Checked before it is saved: the .gz must unzip back to exactly $file. */
        if (($data = @file_get_contents($file)) === false) { echo "ERROR: Cannot read [$file]\n"; return false; }
        $gz = gzencode($data, 9);
        if ($gz === false || md5((string) @gzdecode($gz)) !== md5($data)) { echo "ERROR: Cannot gzip [$file]\n"; return false; }
        $part = "$gz_file.part";
        if (@file_put_contents($part, $gz) !== strlen($gz) || !rename($part, $gz_file)) { @unlink($part); echo "ERROR: Cannot write [$gz_file]\n"; return false; }
        return true;
    }
    static function extract_gz_file($gz_file, $dest)
    {   // (Dec 11, 2026) $gz_file -> $dest (written to $dest.part first). Returns true, or false.
        $part = "$dest.part";
        $data = @gzdecode((string) @file_get_contents($gz_file));
        if ($data === false || $data === '') { echo "ERROR: Cannot unzip [$gz_file]\n"; return false; }
        if (@file_put_contents($part, $data) !== strlen($data)) { @unlink($part); echo "ERROR: Cannot write [$dest]\n"; return false; }
        return rename($part, $dest);
    }
    static function make_zip_of_file($file, $zip_file, $entry_name = null)
    {   /* (Dec 7, 2026) $file -> $zip_file with that one file inside, named $entry_name (default basename($file)). Returns true, or false.
           Written here byte by byte (one deflated entry, dated 1980-01-01 00:00, the earliest a zip can hold), not with ZipArchive or the zip
           command: their bytes depend on the time zone and the program's version. So the same content always gives the same zip (same md5),
           on the Mac and on eol-archive, and an unchanged file is seen as unchanged on Zenodo (see upload_new_version_to_zenodo()). */
        $entry_name = $entry_name ?? basename($file);
        if (($data = @file_get_contents($file)) === false) { echo "ERROR: Cannot read [$file]\n"; return false; }
        if (($deflated = gzdeflate($data, 6)) === false) { echo "ERROR: Cannot compress [$file]\n"; return false; }
        $crc = crc32($data); $size = strlen($data); $csize = strlen($deflated); $n = strlen($entry_name);
        $time = 0; $date = (0 << 9) | (1 << 5) | 1; // DOS date 1980-01-01, time 00:00:00
        $local   = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, $time, $date, $crc, $csize, $size, $n, 0) . $entry_name;
        $central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, $time, $date, $crc, $csize, $size, $n, 0, 0, 0, 0, 0, 0) . $entry_name;
        $end     = pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($central), strlen($local) + $csize, 0);
        $part = "$zip_file.part";
        if (@file_put_contents($part, $local . $deflated . $central . $end) === false || !rename($part, $zip_file)) {
            @unlink($part); echo "ERROR: Cannot write zip file [$zip_file]\n"; return false;
        }
        return true;
    }
    static function extract_file_from_zip($zip_file, $entry_name, $dest)
    {   /* (Dec 7, 2026) the file $entry_name inside $zip_file -> $dest (written to $dest.part first). Returns true, or false. */
        $part = "$dest.part";
        @unlink($part);
        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            if (($res = $zip->open($zip_file)) !== true) { echo "ERROR: Cannot open zip file [$zip_file], ZipArchive error code: $res\n"; return false; }
            $in = $zip->getStream($entry_name);
            $ok = $in && ($out = fopen($part, 'w')) && stream_copy_to_stream($in, $out) !== false;
            if ($in) fclose($in);
            if (!empty($out)) fclose($out);
            $zip->close();
        }
        else {
            exec("unzip -p " . escapeshellarg($zip_file) . " " . escapeshellarg($entry_name) . " > " . escapeshellarg($part) . " 2>/dev/null", $output, $exit_code);
            $ok = ($exit_code === 0);
        }
        if (!$ok || !is_file($part) || filesize($part) == 0) { echo "ERROR: No [$entry_name] in [$zip_file], or it cannot be extracted\n"; @unlink($part); return false; }
        return rename($part, $dest);
    }
    private function unzip_zipped_zenodo_files($concept_id, $dest_dir)
    {   // (Dec 7, 2026) right after a download/extraction: Zenodo's sources.tsv.zip -> sources.tsv (ZIPPED_ZENODO_FILES), and the .zip is deleted,
        // before our protected copy is put back, so Zenodo's copy is saved beside the folder as usual (restore_protected_files())
        // (Dec 11, 2026) also a .gz (sources.tsv.gz). A version with more than one, e.g. .gz and .zip: the one listed first is used, the others are deleted.
        $done = array();
        foreach (self::ZIPPED_ZENODO_FILES[(string) $concept_id] ?? array() as $zip => $name) {
            if (!is_file($dest_dir . $zip)) continue;
            if (isset($done[$name])) { unlink($dest_dir . $zip); echo "NOTE: Zenodo's version has both [{$done[$name]}] and [$zip]: [{$done[$name]}] is used, [$zip] is ignored\n"; continue; }
            if (is_file($dest_dir . $name)) { echo "NOTE: Zenodo's version has both [$zip] and [$name]: [$zip] is used\n"; }
            if (!self::decompress_file($dest_dir . $zip, $name, $dest_dir . $name)) { echo "ERROR: Cannot unzip Zenodo's [$zip]; it is kept as it is\n"; continue; }
            chmod($dest_dir . $name, 0644);
            unlink($dest_dir . $zip);
            $done[$name] = $zip;
            echo "Zenodo's [$zip] unzipped to [$name]\n";
        }
    }
    private function rename_old_zenodo_files($concept_id, $dest_dir)
    {   // right after a download/extraction: a Zenodo file with an old name gets our name (RENAMED_ZENODO_FILES),
        // e.g. 22776838: references.tsv -> sources.tsv, before our protected copy is put back
        foreach (self::RENAMED_ZENODO_FILES[(string) $concept_id] ?? array() as $old => $new) {
            if (!is_file($dest_dir . $old)) continue;
            if (is_file($dest_dir . $new)) { echo "NOTE: Zenodo's version has both [$old] and [$new]: [$new] is used, [$old] is ignored\n"; continue; }
            if (rename($dest_dir . $old, $dest_dir . $new)) echo "Zenodo's [$old] is the old name of [$new]: saved as [$new]\n";
            else echo "ERROR: Cannot rename Zenodo's [$old] to [$new]\n";
        }
    }
    private function download_zenodo_files_fresh($arr, $folder_name, $dest_dir, $record_file, $record_id)
    {   // part of download_zenodo_files_individually()
        // always start fresh: delete the destination folder and its contents, then download
        if (is_dir($dest_dir)) recursive_rmdir($dest_dir);
        if (!mkdir($dest_dir, 0775, true)) {
            echo "Cannot create folder [$dest_dir]\n";
            return false;
        }
        foreach ($arr['files'] as $f) {
            $filename = basename($f['key']); // basename(): never write outside input_files/
            $dest     = $dest_dir . $filename;
            if (!$this->download_url_to_file($f['url'], $dest)) return false;
            if (preg_match('/^md5:([0-9a-f]{32})$/i', (string) $f['checksum'], $m) && md5_file($dest) !== strtolower($m[1])) {
                unlink($dest);
                echo "Checksum mismatch, deleted [$filename]\n";
                return false;
            }
            chmod($dest, 0644);
            echo "Downloaded [$filename]\n";
        }
        file_put_contents($record_file, $record_id);
        $this->files_freshly_downloaded = true;
        echo "Downloaded " . count($arr['files']) . " file(s) to [$folder_name/input_files/] (record $record_id)\n";
        return $dest_dir;
    }
    function add_missing_header_rows($concept_id, $input_dir)
    {   // some Zenodo datasets have files without a header row; add it right after a fresh download
        // e.g. 22776838 (References): sources.tsv (references.tsv before Nov 27, 2026) starts with data, needs "identifier<TAB>citation" as 1st row
        // An old header row (e.g. "identifier<TAB>full_reference") is replaced, not kept below the new one.
        $required = array('22776838' => array('sources.tsv' => "identifier\tcitation"));
        $old_headers = array('22776838' => array('sources.tsv' => array("identifier\tfull_reference")));
        foreach ($required[(string) $concept_id] ?? array() as $filename => $header) {
            $file = rtrim($input_dir, '/') . "/$filename";
            if (!is_file($file)) continue;
            if (!($fp = fopen($file, "r"))) { echo "Cannot read [$file]\n"; continue; }
            $first_line = rtrim((string) fgets($fp), "\r\n");
            fclose($fp);
            if ($first_line === $header) continue;
            $replace = in_array($first_line, $old_headers[(string) $concept_id][$filename] ?? array(), true);
            // write header + original contents (without an old header row) to a .part file, then replace the original
            $part = $file . ".part";
            if (!($out = fopen($part, "w")) || !($in = fopen($file, "r"))) { echo "Cannot add header row to [$file]\n"; continue; }
            fwrite($out, $header . "\n");
            if ($replace) { fgets($in); echo "Old header row [" . str_replace("\t", ", ", $first_line) . "] replaced\n"; }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            rename($part, $file);
            chmod($file, 0644);
            echo "Added header row to [$filename]\n";
        }
    }
    private function set_aside_protected_files($concept_id, $dest_dir)
    {   // before input_files/ is deleted: move our locally updated files (PROTECTED_INPUT_FILES) out of it
        // returns array(filename => path of the set-aside copy)
        $saved = array();
        if (!empty($this->param['overwrite_protected_files_YN'])) { // missing param = 0
            echo "overwrite_protected_files_YN = 1: protected files will be replaced by Zenodo's copy\n";
            return $saved;
        }
        foreach (self::PROTECTED_INPUT_FILES[(string) $concept_id] ?? array() as $filename) {
            $file = $dest_dir . $filename;
            if (!is_file($file) || filesize($file) == 0) continue; // nothing local yet, e.g. first download
            $aside = dirname(rtrim($dest_dir, '/')) . "/$filename.local_protected"; // outside input_files/, so it survives
            if (!rename($file, $aside)) exit("\nERROR: Cannot protect [$file], stopped so it isn't overwritten.\n");
            $saved[$filename] = $aside;
        }
        return $saved;
    }
    private function restore_protected_files($saved, $dest_dir, $concept_id)
    {   // after extraction/download: move Zenodo's new copy (if any) beside the folder, then put our local file back
        // e.g. TB_files/22776838_Sources/sources_from_zenodo_record23100000.tsv -- outside input_files/, so get_generic_file_path() never uses it
        if (!empty($this->param['overwrite_protected_files_YN'])) { // our local file was replaced by Zenodo's copy on purpose
            foreach (self::PROTECTED_INPUT_FILES[(string) $concept_id] ?? array() as $filename) $this->copy_to_github_folder($dest_dir . $filename);
        }
        foreach ($saved as $filename => $aside) {
            if (!is_dir($dest_dir)) mkdir($dest_dir, 0775, true); // e.g. the download failed after the folder was deleted
            $file = $dest_dir . $filename;
            if (is_file($file)) {
                $record_file = dirname(dirname(rtrim($dest_dir, '/'))) . "/$concept_id.record_id";
                $label       = is_file($record_file) ? "record" . trim(file_get_contents($record_file)) : date("Ymd_His");
                $zenodo_copy = dirname(rtrim($dest_dir, '/')) . "/" . pathinfo($filename, PATHINFO_FILENAME) . "_from_zenodo_$label." . pathinfo($filename, PATHINFO_EXTENSION);
                if (!rename($file, $zenodo_copy)) { echo "ERROR: Cannot move Zenodo's [$filename] to [$zenodo_copy]\n"; $zenodo_copy = false; }
                else echo "Zenodo's [$filename] saved as [" . basename($zenodo_copy) . "]\n";
            }
            else $zenodo_copy = false;
            if (!rename($aside, $file)) { echo "ERROR: Cannot restore our local [$filename], it is at [$aside]\n"; continue; }
            echo "Kept our local [$filename] (protected, has local updates)\n";
            if ($zenodo_copy) $this->suggest_zenodo_merge($concept_id, $filename, $file, $zenodo_copy);
        }
    }
    /* ---------- Sync merge (3-way): applies Zenodo's additions, changes AND deletions to our local protected file ----------
       base   = the Zenodo version we last synced with, kept beside the dataset folder, e.g.
                TB_files/22776838_Sources/sources_zenodo_base_record23682595.tsv
       Zenodo = Zenodo's new copy (sources_from_zenodo_record<N>.tsv); local = our master in input_files/
       Rows are compared as (identifier, rest of the row) pairs:
         in base, not on Zenodo  -> deleted on Zenodo  -> removed from local too
         on Zenodo, not in base  -> added on Zenodo    -> added to local (if not there yet)
         in local, not in base   -> our own addition   -> kept
       A changed citation is a deletion + an addition, so Zenodo's new citation replaces the old one. */
    function find_zenodo_base($local_file, $filename)
    {   // newest base copy beside the dataset folder, or false
        $folder = dirname(dirname($local_file));
        $stem = pathinfo($filename, PATHINFO_FILENAME); $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $bases = glob("$folder/{$stem}_zenodo_base_*.$ext") ?: array();
        usort($bases, fn($a, $b) => filemtime($b) <=> filemtime($a));
        return $bases[0] ?? false;
    }
    function set_zenodo_base($local_file, $filename, $source, $label)
    {   // saves $source as the new base (e.g. label 'record23682595'); older bases are deleted. Returns the base path, or false.
        $folder = dirname(dirname($local_file));
        $stem = pathinfo($filename, PATHINFO_FILENAME); $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $base = "$folder/{$stem}_zenodo_base_$label.$ext";
        if (realpath($source) !== realpath($base)) {
            if (!copy($source, "$base.tmp") || !rename("$base.tmp", $base)) { @unlink("$base.tmp"); echo "ERROR: Cannot save the base [$base]\n"; return false; }
        }
        foreach (glob("$folder/{$stem}_zenodo_base_*.$ext") ?: array() as $old) if ($old !== $base) unlink($old);
        echo "Sync base is now: [" . basename($base) . "]\n";
        return $base;
    }
    private function read_tsv_pairs($file)
    {   // array('header' => header line or null, 'header_eol' => its line ending, 'pairs' => array("identifier\tvalue" => original line)),
        // in file order; blank lines skipped
        $header = null; $header_eol = null; $pairs = array();
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line_no => $line) {
            $cr = str_ends_with($line, "\r");
            $line = rtrim($line, "\r");
            if (trim($line) === '') continue;
            $tmp = explode("\t", $line, 2);
            if ($line_no == 0 && trim($tmp[0]) === 'identifier') { $header = $line; $header_eol = $cr ? "\r\n" : "\n"; continue; }
            $pairs[trim($tmp[0]) . "\t" . trim($tmp[1] ?? '')] = $line;
        }
        return array('header' => $header, 'header_eol' => $header_eol, 'pairs' => $pairs);
    }
    private function three_way_diff($local_file, $base_file, $zenodo_copy)
    {   // returns array('added' => pairs to add, 'removed' => pairs to remove, 'conflicts' => identifiers changed on both sides, 'local', 'zenodo')
        $L = $this->read_tsv_pairs($local_file); $B = $this->read_tsv_pairs($base_file); $Z = $this->read_tsv_pairs($zenodo_copy);
        $z_added   = array_diff_key($Z['pairs'], $B['pairs']); // added/changed on Zenodo since the base
        $z_removed = array_diff_key($B['pairs'], $Z['pairs']); // deleted/changed on Zenodo since the base
        $added     = array_diff_key($z_added, $L['pairs']);   // not in local yet
        $removed   = array_intersect_key($L['pairs'], $z_removed); // still in local
        // identifiers we changed locally since the base AND Zenodo changed too -> review
        $id = fn($key) => explode("\t", $key, 2)[0];
        $z_ids = array_flip(array_map($id, array_keys($z_added + $z_removed)));
        $l_ids = array_flip(array_map($id, array_keys(array_diff_key($L['pairs'], $B['pairs']) + array_diff_key($B['pairs'], $L['pairs']))));
        $conflicts = array_keys(array_intersect_key($z_ids, $l_ids));
        // for those identifiers Zenodo's rows win (the data managers' version), so no identifier ends up with both versions; logged as usual
        foreach ($conflicts as $cid) {
            foreach ($Z['pairs'] as $key => $line) if ($id($key) === $cid && !isset($L['pairs'][$key])) $added[$key] = $line;
            foreach ($L['pairs'] as $key => $line) if ($id($key) === $cid && !isset($Z['pairs'][$key])) $removed[$key] = $line;
        }
        return array('added' => $added, 'removed' => $removed, 'conflicts' => $conflicts, 'local' => $L, 'zenodo' => $Z);
    }
    function sync_zenodo_copy_into_local($concept_id, $filename = 'sources.tsv', $zenodo_copy = null, $dry_run = false)
    {   /* Sync merge: applies Zenodo's additions, changes and deletions since the base to our local file; keeps our own additions.
        $zenodo_copy: default the newest unmerged copy beside the dataset folder. $dry_run: only report, change nothing.
        Our local file is backed up first and rewritten safely (tmp file, then rename). A log of every added/removed row is saved.
        Afterwards Zenodo's copy becomes the new base, and is renamed ..._merged so it isn't suggested again.
        Returns array('added', 'removed', 'conflicts', 'log_file'), or false. */
        $this->unmerged_checked["$concept_id/$filename"] = true; // no merge suggestion from get_generic_file_path() below
        if (!($local_file = $this->get_generic_file_path($concept_id, $filename, false))) { echo "ERROR: No local [$filename] for [$concept_id]\n"; return false; }
        if (!$zenodo_copy) {
            if (!($copies = $this->find_unmerged_zenodo_copies($local_file, $filename))) { echo "No unmerged Zenodo copy of [$filename] found. Nothing to sync.\n"; return false; }
            $zenodo_copy = $copies[0];
        }
        if (!is_file($zenodo_copy)) { echo "ERROR: No file [$zenodo_copy]\n"; return false; }
        if (!($base = $this->find_zenodo_base($local_file, $filename))) {
            echo "ERROR: No sync base yet for [$filename], so deletions on Zenodo can't be told apart from our own additions. Nothing was changed.\n"
               . "Set the base to the Zenodo version our local file was last in step with, e.g. if Zenodo's copy has nothing we don't have:\n"
               . "    php do_reference_mtce.php _ '{\"task\": \"set_zenodo_base_references\"}'\n";
            return false;
        }
        echo "Sync: Zenodo's [" . basename($zenodo_copy) . "] into our local [$local_file]\n      base: [" . basename($base) . "]" . ($dry_run ? " (dry run, nothing is changed)" : '') . "\n";
        $d = $this->three_way_diff($local_file, $base, $zenodo_copy);
        $orig = count($d['local']['pairs']); $final = $orig + count($d['added']) - count($d['removed']);
        $id_of = fn($line) => trim(explode("\t", $line, 2)[0]);
        foreach (array('removed', 'added') as $what) {
            if (!$d[$what]) continue;
            echo ucfirst($what) . " on Zenodo since the base (" . count($d[$what]) . " rows), e.g.:\n";
            foreach (array_slice($d[$what], 0, 10) as $line) echo "    " . mb_substr($line, 0, 150) . "\n";
        }
        if ($d['conflicts']) echo "NOTE: " . count($d['conflicts']) . " identifier(s) were changed both by us and on Zenodo since the base; Zenodo's version replaces ours (see the log), please review: [" . implode("], [", array_slice($d['conflicts'], 0, 20)) . "]\n";

        $ret = array('added' => count($d['added']), 'removed' => count($d['removed']), 'conflicts' => count($d['conflicts']), 'log_file' => null);
        if ($dry_run || (!$d['added'] && !$d['removed'])) {
            if (!$d['added'] && !$d['removed']) echo "Nothing to change: Zenodo's changes since the base are already in our local file.\n";
            echo "orig total rows: " . number_format($orig) . "\nadded rows: " . number_format($ret['added']) . "\nremoved rows: " . number_format($ret['removed']) . "\nfinal total rows: " . number_format($dry_run ? $final : $orig) . ($dry_run ? " (after the sync)" : '') . "\n";
            if ($dry_run) return $ret;
        }
        else {
            $stem = pathinfo($filename, PATHINFO_FILENAME); $ext = pathinfo($filename, PATHINFO_EXTENSION); $date = date("Ymd_His");
            $backup = self::history_dir($stem) . "{$stem}_{$concept_id}_backup_$date.$ext"; // (Dec 8, 2026) e.g. sources_history/
            if (!copy($local_file, $backup)) { echo "ERROR: Cannot backup [$local_file]\n"; return false; }
            echo "Backup: [$backup]\n";
            // local rows in their order, minus the removed ones, then the added ones in Zenodo's order
            // (Dec 23, 2026) every line ends in "\n" (was: the file's own line endings, CRLF for sources.tsv); read_tsv_pairs() already removed the "\r"
            $eol = "\n";
            $lines = array();
            foreach ($d['local']['pairs'] as $key => $line) if (!isset($d['removed'][$key])) $lines[] = $line;
            foreach ($d['added'] as $line) $lines[] = $line;
            $header = ($d['local']['header'] !== null) ? $d['local']['header'] . $eol : '';
            $tmp = "$local_file.tmp";
            if (file_put_contents($tmp, $header . implode($eol, $lines) . $eol) === false || !rename($tmp, $local_file)) { @unlink($tmp); echo "ERROR: Cannot update [$local_file]\n"; return false; }
            $log = self::history_dir($stem) . "{$stem}_{$concept_id}_zenodo_sync_$date.tsv";
            $rows = array("action\tidentifier\trow");
            foreach ($d['removed'] as $line) $rows[] = "removed\t" . $id_of($line) . "\t" . str_replace("\t", " | ", $line);
            foreach ($d['added'] as $line)   $rows[] = "added\t"   . $id_of($line) . "\t" . str_replace("\t", " | ", $line);
            file_put_contents($log, implode("\n", $rows) . "\n");
            $ret['log_file'] = $log;
            $now = count($this->read_tsv_pairs($local_file)['pairs']);
            echo "Updated: [$local_file]\nLog of the changes: [$log]\n";
            echo "orig total rows: " . number_format($orig) . "\nadded rows: " . number_format($ret['added']) . "\nremoved rows: " . number_format($ret['removed']) . "\nfinal total rows: " . number_format($now) . "\n";
            if ($now != $final) echo "WARNING: orig + added - removed != final\n";
            $this->copy_to_github_folder($local_file);
        }
        // Zenodo's copy is now the base for the next sync, and is marked as merged
        $label = preg_match('/_from_zenodo_(record\d+)/', basename($zenodo_copy), $m) ? $m[1] : date("Ymd_His");
        if (!$this->set_zenodo_base($local_file, $filename, $zenodo_copy, $label)) return false;
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        if (str_contains(basename($zenodo_copy), '_from_zenodo_') && !str_ends_with($zenodo_copy, "_merged.$ext")) {
            $merged = preg_replace('/\.' . preg_quote($ext, '/') . '$/', "_merged.$ext", $zenodo_copy);
            if (rename($zenodo_copy, $merged)) echo "Zenodo's copy marked as merged: [" . basename($merged) . "]\n";
        }
        // identifiers still listed more than once in our local file
        $ids = array(); foreach ($this->read_tsv_pairs($local_file)['pairs'] as $key => $line) { $i = explode("\t", $key, 2)[0]; $ids[$i] = ($ids[$i] ?? 0) + 1; }
        echo "Identifiers listed more than once in our local file now: " . count(array_filter($ids, fn($n) => $n > 1)) . "\n";
        return $ret;
    }
    function lf_line_endings($file)
    {   /* (Dec 23, 2026) Our .tsv files end their lines with "\n" only (LF, Unix), never "\r\n" (CRLF, Windows): asked by a user of sources.tsv,
           whose line-based tools (cut, awk, join, ...) kept the "\r" as part of the last column. The master sources.tsv had CRLF rows (from its
           first version) and an LF header. Rewrites $file in place if a line ends in "\r\n" or the last line has no "\n": each line's ending "\r"
           is removed and every line ends in "\n". Nothing else changes (a "\r" inside a line stays). A file already in LF isn't touched.
           Returns the number of lines changed (0: already LF), or false. */
        if (!is_file($file) || !($in = fopen($file, 'rb'))) return false;
        $n = 0; $no_final = false;
        while (($line = fgets($in)) !== false) {
            if (str_ends_with($line, "\r\n")) $n++;
            elseif (!str_ends_with($line, "\n")) $no_final = true;
        }
        if (!$n && !$no_final) { fclose($in); return 0; }
        rewind($in);
        $tmp = "$file.lf_tmp";
        if (!($out = fopen($tmp, 'wb'))) { fclose($in); return false; }
        $ok = true;
        while (($line = fgets($in)) !== false) if (fwrite($out, rtrim($line, "\r\n") . "\n") === false) { $ok = false; break; }
        fclose($in); fclose($out);
        $perms = fileperms($file) & 0777;
        if (!$ok || !rename($tmp, $file)) { @unlink($tmp); echo "ERROR: Cannot rewrite [$file] with LF line endings\n"; return false; }
        @chmod($file, $perms);
        echo "Line endings: [" . basename($file) . "] now ends every line with \\n only (" . number_format($n) . " lines were \\r\\n" . ($no_final ? ", and a final \\n added" : '') . ")\n";
        return $n + ($no_final ? 1 : 0);
    }
    function copy_to_github_folder($file)
    {   // copies $file to GITHUB_COPY_FOLDER (same file name; the master as source.tsv.gz, GITHUB_MASTER_NAME), but only if it is one of the 2 files kept there:
        //   CONTENT_RESOURCE_LOCAL_PATH/unmappable_identifiers.tsv
        //   our master sources: CONTENT_RESOURCE_LOCAL_PATH/TB_files/22776838_*/input_files/sources.tsv
        // other files (e.g. test copies) are ignored. Returns the path of the copy, or false.
        $real = realpath($file);
        $base = realpath(CONTENT_RESOURCE_LOCAL_PATH);
        if (!$real || !$base) return false;
        $tracked = ($real === "$base/unmappable_identifiers.tsv")
                || preg_match('#^' . preg_quote("$base/TB_files/", '#') . '22776838_[^/]+/input_files/sources\.tsv$#', $real);
        if (!$tracked) return false;
        // (Dec 11, 2026) the master goes to the repo gzipped, as sources.tsv.gz (77,646 rows after the FishBase references were added).
        // gzencode() writes no file name and no time stamp, so the same master always gives the same .gz: no git change unless the master changed.
        // (Dec 24, 2026) as source.tsv.gz (GITHUB_MASTER_NAME, the name on Zenodo; was sources.tsv.gz): the old one is removed, see the end
        $gzip = (basename($real) === 'sources.tsv');
        $dest = static::GITHUB_COPY_FOLDER . ($gzip ? self::GITHUB_MASTER_NAME : basename($real));
        if (!is_dir(static::GITHUB_COPY_FOLDER)) { echo "NOTE: GitHub folder not found, [" . basename($real) . "] not copied: [" . static::GITHUB_COPY_FOLDER . "]\n"; return false; }
        $md5_real = md5_file($real);
        $md5_dest = !is_file($dest) ? '' : ($gzip ? md5((string) @gzdecode((string) file_get_contents($dest))) : md5_file($dest)); // for the .gz: md5 of what it unzips to
        if ($md5_dest === $md5_real) echo "GitHub folder copy already up to date: [$dest]\n";
        else {
            $tmp = "$dest.tmp"; // write to a temp file first, so a failed copy can't leave a half-written file
            if ($gzip) {
                $gz = gzencode((string) file_get_contents($real), 9);
                $ok = $gz !== false && md5((string) gzdecode($gz)) === $md5_real && file_put_contents($tmp, $gz) === strlen($gz) && rename($tmp, $dest);
            }
            else $ok = copy($real, $tmp) && rename($tmp, $dest);
            if (!$ok) { @unlink($tmp); echo "ERROR: Cannot " . ($gzip ? "gzip" : "copy") . " [$real] to [$dest]\n"; return false; }
            echo ($gzip ? "Gzipped" : "Copied") . " to GitHub folder: [$dest]\n";
        }
        $plain = static::GITHUB_COPY_FOLDER . basename($real);
        if ($gzip && is_file($plain)) echo "NOTE: the plain [" . basename($real) . "] is still in the GitHub folder. The repo now keeps [" . basename($dest) . "] instead; "
                                        . "remove the plain one from the repo with: cd \"" . static::GITHUB_COPY_FOLDER . "\" && git rm " . basename($real) . "\n";
        // (Dec 24, 2026) the master's old name in the repo (sources.tsv.gz) is removed once source.tsv.gz is there; git shows it as a rename to commit
        $old = static::GITHUB_COPY_FOLDER . 'sources.tsv.gz';
        if ($gzip && $old !== $dest && is_file($old) && is_file($dest)) {
            if (unlink($old)) echo "Removed the old name [sources.tsv.gz] from the GitHub folder (the repo now keeps [" . basename($dest) . "]). Commit the rename: cd \""
                                   . static::GITHUB_COPY_FOLDER . "\" && git add -A sources.tsv.gz " . basename($dest) . " && git commit -m \"sources.tsv.gz renamed source.tsv.gz\"\n";
            else echo "WARNING: Cannot remove the old [sources.tsv.gz] from the GitHub folder; remove it by hand (the repo now keeps [" . basename($dest) . "])\n";
        }
        return $dest;
    }
    protected function compare_with_zenodo_copy($local_file, $zenodo_copy)
    {   // for protected files whose 1st column is the identifier (e.g. sources.tsv: identifier, citation)
        // compares (identifier, rest of the row) pairs; a header row (1st field 'identifier') and blank lines are skipped
        // returns array('new_rows' => rows of identifiers we don't have, 'new_ids' => count,
        //               'conflicts' => array(identifier => array('local' => values, 'zenodo' => values we don't have for it)))
        $read = function ($file) {
            $pairs = array();
            foreach (file($file, FILE_IGNORE_NEW_LINES) as $line_no => $line) {
                $line = rtrim($line, "\r");
                if (trim($line) === '') continue;
                $tmp = explode("\t", $line, 2);
                $id = trim($tmp[0]);
                if ($line_no == 0 && $id === 'identifier') continue; // header
                $pairs[$id][trim($tmp[1] ?? '')] = $line;
            }
            return $pairs;
        };
        $local = $read($local_file); $zenodo = $read($zenodo_copy);
        $new_rows = array(); $new_ids = 0; $conflicts = array();
        foreach ($zenodo as $id => $values) {
            if (!isset($local[$id])) { $new_ids++; foreach ($values as $line) $new_rows[] = $line; continue; }
            $missing = array_diff_key($values, $local[$id]); // Zenodo has a value we don't have for this identifier
            if ($missing) $conflicts[$id] = array('local' => array_keys($local[$id]), 'zenodo' => array_keys($missing));
        }
        return array('new_rows' => $new_rows, 'new_ids' => $new_ids, 'conflicts' => $conflicts);
    }
    private function suggest_zenodo_merge($concept_id, $filename, $local_file, $zenodo_copy)
    {   // shows whether Zenodo's copy has changes our local protected file doesn't, and how to merge them
        if ($base = $this->find_zenodo_base($local_file, $filename)) { // sync merge: also sees deletions and changed citations
            $d = $this->three_way_diff($local_file, $base, $zenodo_copy);
            if (!$d['added'] && !$d['removed']) {
                echo "Zenodo's copy [" . basename($zenodo_copy) . "]: its changes since the base are already in our local [$filename]. No sync needed.\n";
                return false;
            }
            echo "\nSUGGESTION: Zenodo's copy [" . basename($zenodo_copy) . "] has changes since the base [" . basename($base) . "]:\n"
               . "  - rows to add: " . number_format(count($d['added'])) . "\n  - rows to remove (deleted or changed on Zenodo): " . number_format(count($d['removed'])) . "\n"
               . ($d['conflicts'] ? "  - identifiers changed both by us and on Zenodo: " . count($d['conflicts']) . "\n" : '')
               . "  To preview, then apply them to our local file, run:\n";
            if ($filename == 'sources.tsv') echo "    php do_reference_mtce.php _ '{\"task\": \"sync_zenodo_references\", \"dry_run_YN\": 1}'\n    php do_reference_mtce.php _ '{\"task\": \"sync_zenodo_references\"}'\n  or call:\n";
            echo "    \$this->sync_zenodo_copy_into_local($concept_id, '$filename');\n\n";
            return true;
        }
        $diff = $this->compare_with_zenodo_copy($local_file, $zenodo_copy);
        if (!$diff['new_ids'] && !$diff['conflicts']) {
            echo "Zenodo's copy [" . basename($zenodo_copy) . "] has nothing that our local [$filename] doesn't have. No merge needed.\n";
            return false;
        }
        echo "\nSUGGESTION: Zenodo's copy [" . basename($zenodo_copy) . "] has changes not in our local [$filename]:\n"
           . "  - new identifiers: " . number_format($diff['new_ids']) . " (" . number_format(count($diff['new_rows'])) . " rows)\n"
           . "  - identifiers with a different value on Zenodo: " . number_format(count($diff['conflicts'])) . "\n"
           . "  To merge them into our local file, run:\n";
        if ($filename == 'sources.tsv') echo "    php do_reference_mtce.php _ '{\"task\": \"merge_zenodo_references\"}'\n  or call:\n";
        echo "    \$this->merge_zenodo_copy_into_local($concept_id, '$filename');\n\n";
        return true;
    }
    function check_unmerged_zenodo_copies($concept_id, $filename, $local_file)
    {   // once per run per file: if a Zenodo copy saved beside the folder hasn't been merged yet, show the merge suggestion
        if (isset($this->unmerged_checked["$concept_id/$filename"])) return;
        $this->unmerged_checked["$concept_id/$filename"] = true;
        if (!($copies = $this->find_unmerged_zenodo_copies($local_file, $filename))) return;
        if (count($copies) > 1) echo "NOTE: " . count($copies) . " unmerged Zenodo copies of [$filename]; the newest is used: [" . basename($copies[0]) . "]\n";
        $this->suggest_zenodo_merge($concept_id, $filename, $local_file, $copies[0]);
    }
    protected function find_unmerged_zenodo_copies($local_file, $filename)
    {   // Zenodo copies saved by restore_protected_files() beside the dataset folder, newest first; merged ones end in _merged
        // e.g. TB_files/22776838_Sources/sources_from_zenodo_record23100000.tsv
        $folder = dirname(dirname($local_file));
        $stem = pathinfo($filename, PATHINFO_FILENAME); $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $copies = array_filter(glob("$folder/{$stem}_from_zenodo_*.$ext") ?: array(), fn($f) => !str_ends_with($f, "_merged.$ext"));
        usort($copies, fn($a, $b) => filemtime($b) <=> filemtime($a));
        return array_values($copies);
    }
    function merge_zenodo_copy_into_local($concept_id, $filename = 'sources.tsv', $zenodo_copy = null)
    {   /* Merges Zenodo's copy of a protected file into our local file, e.g. (22776838, 'sources.tsv'):
            - identifiers only on Zenodo: their rows are added to our local file
            - identifiers in both, but Zenodo has a different value: NOT changed; listed in a conflicts TSV for review
            - identifiers only in our local file (our additions): kept
        $zenodo_copy: default the newest unmerged copy beside the dataset folder.
        The local file is backed up first; the Zenodo copy is then renamed to ..._merged.tsv, so it isn't suggested again.
        Returns array('added' => rows added, 'new_ids' => n, 'conflicts' => n, 'conflicts_file' => path or null), or false. */
        $this->unmerged_checked["$concept_id/$filename"] = true; // no merge suggestion from get_generic_file_path() below
        if (!($local_file = $this->get_generic_file_path($concept_id, $filename, false))) { echo "ERROR: No local [$filename] for [$concept_id]\n"; return false; }
        if (!$zenodo_copy) {
            if (!($copies = $this->find_unmerged_zenodo_copies($local_file, $filename))) { echo "No unmerged Zenodo copy of [$filename] found. Nothing to merge.\n"; return false; }
            $zenodo_copy = $copies[0];
        }
        if (!is_file($zenodo_copy)) { echo "ERROR: No file [$zenodo_copy]\n"; return false; }
        echo "Merging Zenodo's [" . basename($zenodo_copy) . "] into our local [$local_file]\n";
        $diff = $this->compare_with_zenodo_copy($local_file, $zenodo_copy);
        $stem = pathinfo($filename, PATHINFO_FILENAME); $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $count_rows = function ($file) { // non-blank rows, without the header
            $n = 0;
            foreach (file($file, FILE_IGNORE_NEW_LINES) as $i => $line) if (trim($line) !== '' && !($i == 0 && trim(explode("\t", $line)[0]) === 'identifier')) $n++;
            return $n;
        };
        $orig = $count_rows($local_file);

        if ($diff['new_rows']) {
            $backup = self::history_dir($stem) . "{$stem}_{$concept_id}_backup_" . date("Ymd_His") . ".$ext"; // (Dec 8, 2026) e.g. sources_history/
            if (!copy($local_file, $backup)) { echo "ERROR: Cannot backup [$local_file]\n"; return false; }
            echo "Backup: [$backup]\n";
            // (Dec 23, 2026) LF only: the file's CRLF lines (if any) become LF first, then the new rows are added with "\n" (was: the file's own line endings)
            if ($this->lf_line_endings($local_file) === false) { echo "ERROR: Cannot update [$local_file]\n"; return false; } // also ends the last row with "\n"
            $eol = "\n";
            $fhandle = fopen($local_file, "a");
            foreach ($diff['new_rows'] as $row) fwrite($fhandle, $row . $eol);
            fclose($fhandle);
            $this->copy_to_github_folder($local_file);
        }
        $final = $count_rows($local_file);
        echo "orig total rows: " . number_format($orig) . "\nadded rows: " . number_format(count($diff['new_rows'])) . " (" . number_format($diff['new_ids']) . " new identifiers)\nfinal total rows: " . number_format($final) . "\n";
        if ($orig + count($diff['new_rows']) != $final) echo "WARNING: orig + added != final\n";

        $conflicts_file = null;
        if ($diff['conflicts']) {
            $conflicts_file = self::history_dir($stem) . "{$stem}_{$concept_id}_zenodo_conflicts_" . date("Ymd_His") . ".tsv";
            $rows = array("identifier\tlocal_value\tzenodo_value");
            foreach ($diff['conflicts'] as $id => $c) foreach ($c['zenodo'] as $value) $rows[] = "$id\t" . implode(" || ", $c['local']) . "\t$value";
            file_put_contents($conflicts_file, implode("\n", $rows) . "\n");
            echo "NOTE: " . count($diff['conflicts']) . " identifier(s) have a different value on Zenodo; our local values were kept. Review: [$conflicts_file]\n";
        }
        $merged = preg_replace('/\.' . preg_quote($ext, '/') . '$/', "_merged.$ext", $zenodo_copy);
        if (rename($zenodo_copy, $merged)) echo "Zenodo's copy marked as merged: [" . basename($merged) . "]\n";
        else echo "WARNING: Cannot rename [$zenodo_copy] to [$merged]; it may be suggested again\n";
        return array('added' => count($diff['new_rows']), 'new_ids' => $diff['new_ids'], 'conflicts' => count($diff['conflicts']), 'conflicts_file' => $conflicts_file);
    }
    function upload_new_version_to_zenodo($concept_id, $local_file, $options = array())
    {   /* Uploads $local_file to a Zenodo dataset as a new version, e.g.
            upload_new_version_to_zenodo(22776838, '.../22776838_Sources/input_files/sources.tsv')
        Steps: new-version draft of the latest version -> replace the file of the same name (other files are kept, as Zenodo
               copies them into the draft) -> publication_date = today [+ version label] -> publish only if asked.
        $options:
            'publish'  => false (default): stop at the draft, so it can be reviewed on Zenodo first. true: publish now -- CANNOT be undone.
            'version'  => version label of the new version, e.g. '2026-10-27'; default: keep the label copied from the previous version
            'filename' => file name on Zenodo; default basename($local_file)
            'also_files' => (Dec 9, 2026) more local files to replace (or add) in the SAME new version, each under its own basename,
                          e.g. array('.../traits.tsv') with $local_file '.../taxon.txt': one version with both files changed.
            'remove_files' => other file names to remove from the new version, e.g. array('terms_0.9.tsv') when uploading terms_1.0.tsv
                          (a renamed file isn't replaced by the same-name rule). Each one must be in the draft, or nothing is published.
            'tool'     => our tool's name, e.g. 'Terms Maintenance', 'References Maintenance', 'Full Reference Search': adds
                          "-(auto uploaded by <code>{tool}</code> MM-DD-YYYY)-" at the bottom of the description (earlier lines are kept;
                          see add_auto_upload_line()). Without it the description is left as copied from the previous version.
            'description_filter' => (Dec 16, 2026) a function (string => string) applied to the description copied from the previous
                          version, before the 'tool' line, e.g. to add a line it doesn't have yet. Without it the description is kept as copied.
            'sign_record' => (Dec 21, 2026) true: the 'tool' line also names the new version, "..., record [its number])-" (see version_is_ours())
            'add_related_identifiers' => (Dec 29, 2026) related identifiers (each array('identifier', 'relation', 'scheme', 'resource_type')) added
                          to the metadata copied from the previous version, each only if it isn't there yet (same identifier and relation),
                          e.g. step 8's link to the step 6.1 record (LegacyDwCAMaintenanceAPI). Without it the related identifiers are kept as copied.
            'token'    => Zenodo token; default the ZENODO_TOKEN constant. Sent only in the Authorization header.
            'domain'   => default $this->api['domain'] or https://zenodo.org; e.g. https://sandbox.zenodo.org (needs a sandbox token)
            'dry_run'  => true: only checks (the file, the token, the latest version, the same-file rule, 'remove_files') and says what
                          would be done; no draft is made and nothing is uploaded. Returns array('dry_run' => true, ...).
        Returns array('draft_id', 'draft_url', 'published', 'record_id', 'doi'), or false.
        $this->last_upload_status says why: 'draft', 'published', 'dry_run', 'unchanged' (Zenodo already has this exact file; not an error)
        or 'error'. If something fails before publishing, the new draft is discarded, so a leftover draft won't block the next run.
        (Dec 21, 2026) If Zenodo's answer to "new version" is an error, or the new draft can't be read, the draft (if Zenodo made one) can't
        be discarded: it is left, and the next run reuses it (see find_untouched_zenodo_draft()). Both are tried for about 2 minutes first.
        (Jan 2, 2027) A draft that already has exactly this run's files (the draft of a run before, e.g. the same command without 'publish')
        is reused too: its files aren't uploaded again, its metadata is set again (the same), and with 'publish' it is published. Before,
        "run again with 'publish' => true" stopped there, as the draft's files were no longer the latest version's (Brazilian Flora, Jan 2). */
        $this->last_upload_status = 'error';
        $publish  = !empty($options['publish']);
        $filename = $options['filename'] ?? basename($local_file);
        $token    = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        if (isset($options['domain'])) $this->api['domain'] = $options['domain'];
        $domain   = $this->api['domain'] ?? 'https://zenodo.org';
        if (!is_file($local_file) || filesize($local_file) == 0) { echo "ERROR: No file, or empty file [$local_file]\n"; return false; }
        if (!$token) { echo "ERROR: No Zenodo token (ZENODO_TOKEN)\n"; return false; }
        // (Dec 9, 2026) all the files this version replaces: $filename => local path ('also_files' under their own basenames)
        $uploads = array($filename => $local_file);
        foreach ((array) ($options['also_files'] ?? array()) as $extra) {
            $name = basename((string) $extra);
            if (!is_file($extra) || filesize($extra) == 0) { echo "ERROR: No file, or empty file [$extra] (also_files)\n"; return false; }
            if (isset($uploads[$name])) { echo "ERROR: Two files with the same name [$name]; each file must have its own name\n"; return false; }
            $uploads[$name] = $extra;
        }
        $md5s = array(); foreach ($uploads as $name => $path) $md5s[$name] = md5_file($path);

        // 1. latest published version of the dataset (fresh, not cached)
        if (!($latest = $this->get_zenodo_info_using_conceptID($concept_id, 0))) { echo "ERROR: Cannot get the latest version of [$concept_id]\n"; return false; }
        $record_id = $latest['id'];
        echo "Dataset [$concept_id] \"{$latest['title']}\", latest version: record $record_id" . ($latest['version'] ? ", version {$latest['version']}" : '') . "\n";
        // (Nov 27, 2026) a renamed file replaces its old name, e.g. uploading sources.tsv removes references.tsv from the new version (RENAMED_ZENODO_FILES)
        $keys_now = array_column($latest['files'] ?? array(), 'key');
        foreach (self::RENAMED_ZENODO_FILES[(string) $concept_id] ?? array() as $old => $new) {
            if ($new !== $filename || !in_array($old, $keys_now) || in_array($old, (array) ($options['remove_files'] ?? array()))) continue;
            $options['remove_files'] = array_merge((array) ($options['remove_files'] ?? array()), array($old));
            echo "[$old] is the old name of [$filename]: it will be removed from the new version\n";
        }
        // nothing to upload if the latest version already has this exact file (same md5): a published version can't be deleted
        // (Dec 9, 2026) with several files: 'unchanged' only if every one of them is already there, the same
        $md5 = $md5s[$filename];
        $same = array();
        foreach ($latest['files'] as $f) {
            if (isset($md5s[$f['key']]) && strtolower((string) $f['checksum']) === "md5:" . $md5s[$f['key']]) $same[$f['key']] = true;
        }
        if (count($same) == count($uploads)) {
            echo "Zenodo's latest version (record $record_id) already has " . (count($uploads) == 1 ? "this exact file [$filename] (md5 $md5)" : "these exact files [" . implode('], [', array_keys($uploads)) . "]") . ". Nothing was uploaded.\n";
            $this->last_upload_status = 'unchanged';
            return false;
        }
        foreach (array_keys($same) as $name) echo "NOTE: [$name] is already on Zenodo, the same (md5); it is uploaded again with the other file(s).\n";
        if (!empty($options['dry_run'])) { // say what would be done, change nothing on Zenodo
            $keys = array_column($latest['files'] ?? array(), 'key');
            $remove = array_values(array_diff((array) ($options['remove_files'] ?? array()), array_keys($uploads)));
            foreach ($remove as $old) if (!in_array($old, $keys)) { echo "ERROR: [$old] (remove_files) is not in the latest version. Its files: [" . implode('], [', $keys) . "]\n"; return false; }
            echo "DRY RUN, nothing was changed on Zenodo. A run without \"dry_run\" would:\n";
            echo "  - make a new version draft of record $record_id, with its files: [" . implode('], [', $keys) . "]\n";
            foreach ($remove as $old) echo "  - remove [$old]\n";
            foreach ($uploads as $name => $path) echo "  - " . (in_array($name, $keys) ? "replace [$name] with" : "add [$name]:") . " [$path] (" . number_format(filesize($path)) . " bytes, md5 {$md5s[$name]})\n";
            echo "  - set publication_date " . gmdate("Y-m-d") . " and the Dates entry \"updated\" " . gmdate("Y-m-d") . (isset($options['version']) ? ", version " . $options['version'] : '') . "\n";
            if (!empty($options['description_filter'])) echo "  - update the description with 'description_filter' (if it needs it)\n";
            foreach ((array) ($options['add_related_identifiers'] ?? array()) as $r) echo "  - add the related identifier " . ($r['relation'] ?? '') . " " . ($r['identifier'] ?? '') . " (if it isn't there yet)\n"; // (Dec 29, 2026)
            if (!empty($options['tool'])) echo "  - add at the bottom of the description: " . strip_tags(self::auto_upload_line((string) $options['tool'])) . (!empty($options['sign_record']) ? " (with \", record [the new version's number]\" before \")-\")" : '') . "\n";
            echo "  - " . ($publish ? "PUBLISH it (cannot be undone)" : "stop at the draft, for review on Zenodo (not published)") . "\n";
            $this->last_upload_status = 'dry_run';
            return array('dry_run' => true, 'record_id' => $record_id, 'files' => $keys, 'md5' => $md5);
        }

        // 2. new-version draft. Zenodo returns the original record, with the draft at links.latest_draft
        $has_ours = false; // (Jan 2, 2027) true: the reused open draft already has this run's files
        [$code, $res] = $this->zenodo_api_request('POST', "$domain/api/deposit/depositions/$record_id/actions/newversion", $token);
        if ($code == 201) {
            $draft_url = $res['links']['latest_draft'] ?? null;
            if (!$draft_url && @$res['id'] && $res['id'] != $record_id) $draft_url = "$domain/api/deposit/depositions/" . $res['id']; // in case the draft itself is returned
        }
        else { // e.g. an open draft is left from an earlier run (Zenodo can create the draft and still answer with an error) -> reuse it, if untouched
            // (Dec 21, 2026) and look a few times: a draft Zenodo has just made can take a while to show in its list of drafts
            echo "Zenodo could not create a new version (HTTP $code): " . $this->zenodo_error_message($res) . "\nLooking for an open draft of this dataset...\n";
            $final = self::draft_files_after_upload($latest['files'], $options['remove_files'] ?? array(), $md5s); // (Jan 2, 2027)
            if (!($draft_url = $this->find_untouched_zenodo_draft($domain, $token, $concept_id, $latest, self::ZENODO_DRAFT_TRIES, $final, $has_ours))) {
                echo "ERROR: Cannot create a new version. Nothing was uploaded.\n" . self::leftover_draft_note($domain);
                return false;
            }
        }
        if (!$draft_url) { echo "ERROR: Zenodo did not return the new draft\n" . self::leftover_draft_note($domain); return false; }
        // (Dec 21, 2026) the new draft, asked again a few times: Zenodo can be slow to serve a draft it has just made
        for ($try = 1; ; $try++) {
            [$code, $draft] = $this->zenodo_api_request('GET', $draft_url, $token);
            if (($code == 200 && !empty($draft['id']) && $draft['id'] != $record_id) || $try >= self::ZENODO_DRAFT_TRIES) break;
            echo "Cannot get the new draft yet (HTTP $code), asking again in " . $this->zenodo_wait_seconds . " s (try $try of " . self::ZENODO_DRAFT_TRIES . ")...\n";
            if ($this->zenodo_wait_seconds) sleep($this->zenodo_wait_seconds);
        }
        if ($code != 200 || empty($draft['id']) || $draft['id'] == $record_id) {
            echo "ERROR: Cannot get the new draft (HTTP $code): " . $this->zenodo_error_message($draft) . "\nNothing was uploaded.\n" . self::leftover_draft_note($domain);
            return false;
        }
        $draft_id = $draft['id'];
        $html     = $draft['links']['html'] ?? "$domain/deposit/$draft_id";
        echo "New version draft: $draft_id\n";
        $discard = function ($why) use ($domain, $draft_id, $token, $html) { // remove the unpublished draft after a failure
            echo "ERROR: $why\n";
            [$code] = $this->zenodo_api_request('POST', "$domain/api/deposit/depositions/$draft_id/actions/discard", $token);
            echo ($code == 201 || $code == 204) ? "Draft $draft_id discarded, nothing was published.\n"
                                                : "Could not discard draft $draft_id (HTTP $code); discard it by hand: $html\n";
            return false;
        };

        // (Jan 2, 2027) the draft of a run before, with exactly this run's files: 2b and 3 are already done
        if ($has_ours) echo "Its files are already this run's (" . implode(', ', array_keys($uploads)) . ", same MD5s): not uploaded again.\n";
        // 2b. remove other files asked for ('remove_files'), e.g. the old name of a renamed file
        $remove = $has_ours ? array() : array_values(array_diff((array) ($options['remove_files'] ?? array()), array_keys($uploads)));
        foreach ($remove as $old) {
            $hit = array_values(array_filter($draft['files'] ?? array(), fn($f) => ($f['filename'] ?? '') === $old));
            if (!$hit) return $discard("[$old] (remove_files) is not in the draft");
            [$code, $res] = $this->zenodo_api_request('DELETE', "$domain/api/deposit/depositions/$draft_id/files/" . $hit[0]['id'], $token);
            if ($code != 204) return $discard("Cannot remove [$old] from the draft (HTTP $code): " . $this->zenodo_error_message($res));
            echo "Removed [$old] from the draft (remove_files)\n";
        }

        // 3. replace the file: delete the copy that came from the previous version, then upload ours
        if (!$has_ours && !($bucket = $draft['links']['bucket'] ?? null)) return $discard("The draft has no upload (bucket) link");
        foreach ($has_ours ? array() : $uploads as $up_name => $up_path) { // (Dec 9, 2026) each file of this version ('also_files' too)
            foreach ($draft['files'] ?? array() as $f) {
                if (($f['filename'] ?? '') !== $up_name) continue;
                [$code, $res] = $this->zenodo_api_request('DELETE', "$domain/api/deposit/depositions/$draft_id/files/" . $f['id'], $token);
                if ($code != 204) return $discard("Cannot remove the previous [$up_name] from the draft (HTTP $code): " . $this->zenodo_error_message($res));
                echo "Removed the previous [$up_name] from the draft\n";
            }
            [$code, $res] = $this->zenodo_upload_file($bucket, $up_name, $up_path, $md5s[$up_name], $token); // (Dec 22, 2026) tried again after a 5xx
            if ($code != 200 && $code != 201) return $discard("Upload of [$up_name] failed (HTTP $code): " . $this->zenodo_error_message($res));
            if (strtolower((string) ($res['checksum'] ?? '')) !== "md5:" . $md5s[$up_name]) return $discard("Uploaded [$up_name] has the wrong checksum [" . ($res['checksum'] ?? 'none') . "], expected [md5:" . $md5s[$up_name] . "]");
            echo "Uploaded [$up_name] (" . number_format(filesize($up_path)) . " bytes, md5 verified)\n";
        }

        // 4. metadata: the draft keeps the previous version's metadata; set today's publication date (required to publish) [+ version]
        $metadata = $draft['metadata'] ?? array();
        unset($metadata['prereserve_doi']); // read-only
        // Dates (Dec 1, 2026): the draft's dates come from the deposit API, which leaves out the date of single-day entries
        // (FishBase: [{"type":"created"},{"type":"updated"}] for Created 2017-09-27, Updated 2026-09-13). Sent back like that, Zenodo
        // refuses them (HTTP 400 "metadata.dates: Invalid date provided."), and dropping them lost FishBase's Created date on Nov 23, 2026.
        // So the dates are taken, complete, from the latest published version (the draft is a copy of it), see zenodo_record_dates().
        if (($full = $this->zenodo_record_dates($domain, $record_id, $token)) !== false) {
            if ($full) $metadata['dates'] = $full; else unset($metadata['dates']);
        }
        else echo "NOTE: Cannot read the Dates of record $record_id in full (" . self::ZENODO_LOOKUP_TRIES . " tries); using the draft's (single-day dates may be missing)\n";
        // entries still without any date (only possible when the read above failed) would make Zenodo refuse the update: dropped, and named
        if (isset($metadata['dates']) && is_array($metadata['dates'])) {
            $has_date = fn($d) => trim((string) ($d['start'] ?? '')) !== '' || trim((string) ($d['end'] ?? '')) !== '' || trim((string) ($d['date'] ?? '')) !== '';
            $kept = array_values(array_filter($metadata['dates'], $has_date));
            $gone = array_filter($metadata['dates'], fn($d) => !$has_date($d) && strtolower((string) ($d['type'] ?? '')) !== 'updated'); // "updated" is replaced below anyway
            if ($gone) echo "WARNING: Removed " . count($gone) . " date entr" . (count($gone) == 1 ? "y" : "ies") . " without a date from the metadata (Zenodo refuses them): ["
                          . implode('], [', array_map(fn($d) => (string) ($d['type'] ?? '?'), $gone)) . "]. Add the date(s) again by hand on Zenodo.\n";
            if ($kept) $metadata['dates'] = $kept; else unset($metadata['dates']);
        }
        $metadata['publication_date'] = gmdate("Y-m-d"); // UTC, as Zenodo dates its records
        $no_updated = $metadata; // fallback, in case Zenodo refuses the "updated" date entry below
        // Dates: one "updated" entry = today (UTC), replacing an earlier one; shown on the record page under Dates
        $dates = array_values(array_filter((array) ($metadata['dates'] ?? array()), fn($d) => strtolower((string) ($d['type'] ?? '')) !== 'updated'));
        $dates[] = array('start' => gmdate("Y-m-d"), 'end' => gmdate("Y-m-d"), 'type' => 'updated');
        $metadata['dates'] = $dates;
        if (isset($options['version'])) $metadata['version'] = $no_updated['version'] = (string) $options['version'];
        if (!empty($options['description_filter'])) $metadata['description'] = $no_updated['description'] = (string) call_user_func($options['description_filter'], (string) ($metadata['description'] ?? ''));
        if (!empty($options['add_related_identifiers'])) { // (Dec 29, 2026) each one only if it isn't there yet (DOIs compared without "https://doi.org/", case ignored)
            $norm = fn($id) => strtolower(preg_replace('~^https?://(dx\.)?doi\.org/~i', '', trim((string) $id)));
            $rel = array_values((array) ($metadata['related_identifiers'] ?? array()));
            foreach ((array) $options['add_related_identifiers'] as $r) {
                $there = false;
                foreach ($rel as $x) if ($norm($x['identifier'] ?? '') === $norm($r['identifier'] ?? '') && strcasecmp((string) ($x['relation'] ?? ''), (string) ($r['relation'] ?? '')) === 0) $there = true;
                if (!$there) { $rel[] = $r; echo "Related identifier added: " . ($r['relation'] ?? '') . " " . ($r['identifier'] ?? '') . "\n"; }
            }
            $metadata['related_identifiers'] = $no_updated['related_identifiers'] = $rel;
        }
        // (Dec 21, 2026) 'sign_record' => true: the line also names this new version (its draft ID is its record ID once published), see version_is_ours()
        $sign = !empty($options['sign_record']) ? $draft_id : null;
        if (!empty($options['tool'])) $metadata['description'] = $no_updated['description'] = self::add_auto_upload_line((string) ($metadata['description'] ?? ''), (string) $options['tool'], $sign);
        [$code, $res] = $this->zenodo_api_request('PUT', "$domain/api/deposit/depositions/$draft_id", $token, array('metadata' => $metadata));
        $updated_date = ($code == 200);
        if ($code == 400 && stripos(json_encode($res), 'dates') !== false) { // the "updated" entry was refused: keep the upload, without it
            echo "Zenodo refused the \"updated\" date entry (HTTP 400): " . $this->zenodo_error_message($res) . "\nUpdating the metadata without it...\n";
            $metadata = $no_updated;
            [$code, $res] = $this->zenodo_api_request('PUT', "$domain/api/deposit/depositions/$draft_id", $token, array('metadata' => $metadata));
        }
        if ($code != 200) return $discard("Cannot update the draft's metadata (HTTP $code): " . $this->zenodo_error_message($res));
        echo "Draft metadata: publication_date " . $metadata['publication_date'] . ($updated_date ? ", Dates: updated " . gmdate("Y-m-d") : '') . ", version " . ($metadata['version'] ?? '(none)') . "\n";
        if (!empty($options['tool'])) echo "Description ends with: " . strip_tags(self::auto_upload_line((string) $options['tool'], $sign)) . "\n";

        $ret = array('draft_id' => $draft_id, 'draft_url' => $html, 'published' => false, 'record_id' => null, 'doi' => null);
        if (!$publish) {
            echo "Draft ready for review, NOT published: $html\n";
            echo "Publish it there, or run again with 'publish' => true. Until it is published or discarded, no other new version can be started.\n";
            $this->last_upload_status = 'draft';
            return $ret;
        }

        // 5. publish -- cannot be undone. On failure the draft is kept, so the error can be checked on Zenodo.
        [$code, $res] = $this->zenodo_api_request('POST', "$domain/api/deposit/depositions/$draft_id/actions/publish", $token);
        if ($code != 202) { echo "ERROR: Publish failed (HTTP $code): " . $this->zenodo_error_message($res) . "\nThe draft was kept: $html\n"; return false; }
        $ret['published'] = true;
        $ret['record_id'] = $res['record_id'] ?? $res['id'] ?? $draft_id;
        $ret['doi']       = $res['doi'] ?? null;
        echo "Published new version: record " . $ret['record_id'] . ($ret['doi'] ? ", DOI " . $ret['doi'] : '') . "\n" . $this->zenodo_record_links($ret['record_id'], $concept_id);
        $this->last_upload_status = 'published';
        // (Dec 14, 2026) check 3: the published version's files have our MD5s
        if (!$this->verify_published_zenodo_files($concept_id, $md5s, $ret['record_id'])) { $this->last_upload_status = 'error'; $ret['verified'] = false; }
        else $ret['verified'] = true;
        return $ret;
    }
    function verify_published_zenodo_files($concept_id, $md5s, $record_id = null)
    {   /* (Dec 14, 2026) check 3, after publishing: Zenodo's latest published version of $concept_id (read fresh) has every file of $md5s
           (name => md5) with that MD5. Retried for about a minute, since a just-published record can take a moment to show. Returns true, or false. */
        for ($try = 1; $try <= 12; $try++) {
            $info = $this->get_zenodo_info_using_conceptID($concept_id, 0);
            if ($info && ($record_id === null || (string) $info['id'] === (string) $record_id)) {
                $have = array(); foreach ($info['files'] as $f) $have[$f['key']] = strtolower(preg_replace('/^md5:/i', '', (string) $f['checksum']));
                $bad = array(); foreach ($md5s as $name => $md5) if (($have[$name] ?? '') !== $md5) $bad[] = $name;
                if (!$bad) { echo "Check 3 passed: the published record {$info['id']} has our " . count($md5s) . " file(s), MD5s match.\n"; return true; }
                echo "ERROR: check 3 failed: on the published record {$info['id']}, [" . implode('], [', $bad) . "] missing or with another MD5.\n";
                return false;
            }
            sleep(5);
        }
        echo "ERROR: check 3: cannot read the published version of [$concept_id]" . ($record_id ? " (record $record_id)" : '') . " yet; check it on Zenodo.\n";
        return false;
    }
    static function file_sha256($path)
    {   // (Dec 14, 2026) SHA-256 of a file, streamed by the shell (big files aren't loaded into memory). Returns the hex string, or ''.
        $out = array(); $rc = 0;
        exec("sha256sum " . escapeshellarg($path) . " 2>/dev/null", $out, $rc);
        return ($rc == 0 && preg_match('/^([0-9a-f]{64})\b/', (string) @$out[0], $m)) ? $m[1] : '';
    }
    function compare_with_published_checksums($latest, $files, &$as = null)
    {   /* (Dec 14, 2026) are our local files the ones Zenodo's latest version has? Read from that version's checksums.sha256 (a few hundred
           bytes: the data files aren't downloaded), compared with our files' SHA-256. Works whatever way the files were compressed.
           $latest: from get_zenodo_info_using_conceptID(); $files: name => local path, e.g. 'Traits.tsv' => '.../input_files/Traits.tsv'.
           Returns name => 'unchanged' | 'changed' | 'new' (not in the published list), or false if the version has no (readable) checksums.sha256.
           (Dec 24, 2026) a name published under its old name (e.g. 'Taxon.tsv' for 'taxon.tsv', 'Traits.tsv' for 'trait.tsv') is compared with
           that one; $as gets name => the published name it was compared with, when the two differ. */
        $as = array();
        if (!($published = $this->read_published_checksums($latest))) return false;
        $ret = array();
        foreach ($files as $name => $path) {
            $pub = $name;
            if (!isset($published[$name])) foreach (array_keys($published) as $p) if (self::zenodo_upload_name($p) === self::zenodo_upload_name($name)) { $pub = $as[$name] = $p; break; }
            if (!isset($published[$pub])) { $ret[$name] = 'new'; continue; }
            $ret[$name] = (self::file_sha256($path) === $published[$pub]) ? 'unchanged' : 'changed';
        }
        return $ret;
    }
    function read_published_checksums($latest)
    {   /* (Dec 24, 2026, from compare_with_published_checksums()) the checksums.sha256 of a Zenodo version: unzipped name => SHA-256, in its order.
           null if the version has no checksums.sha256; false if it has one that can't be read. */
        $url = null;
        foreach ($latest['files'] ?? array() as $f) if (($f['key'] ?? '') === 'checksums.sha256') $url = $f['url'];
        if (!$url) return null;
        $ch = curl_init($url);
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'EOL-Zenodo-connector/1.0',
                                     CURLOPT_CONNECTTIMEOUT => 60, CURLOPT_TIMEOUT => 180));
        $body = '';
        for ($try = 1; $try <= 3; $try++) { // Zenodo sometimes answers 503 for a while
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($body !== false && ($code == 200 || $code == 0)) break; // 0: file:// (tests)
            $body = ''; if ($try < 3) sleep(20);
        }
        $published = array();
        foreach (preg_split('/\r?\n/', (string) $body) as $line) if (preg_match('/^([0-9a-f]{64})\s+\*?(.+)$/', trim($line), $m)) $published[$m[2]] = $m[1];
        if (!$published) { echo "NOTE: Cannot read the published checksums.sha256 [$url]\n"; return false; }
        return $published;
    }
    function prepare_zenodo_upload_files($files, $work_dir)
    {   /* (Dec 14, 2026) the files to upload to one Zenodo record.
           $files: unzipped name on Zenodo => local path, e.g. array('taxon.tsv' => '.../input_files/taxon.tsv', 'trait.tsv' => '...').
           (Dec 24, 2026) every file is gzipped, whatever its size (the Data Managers' convention; was: only when a file was 40 MB or more):
           each one into $work_dir (gzip -n -9: no name or time stamp, so the same data always gives the same .gz and MD5), plus
           checksums.sha256 with the SHA-256 of each UNZIPPED file. Streamed by the shell, so big files (GloBI's 2.8 GB trait file) aren't
           loaded into memory. The originals are not changed.
           Check 1 (before uploading): each .gz passes "gzip -t" and unzips to the SHA-256 in checksums.sha256.
           Returns name on Zenodo => local path (e.g. 'taxon.tsv.gz' => '[work_dir]/taxon.tsv.gz', ..., 'checksums.sha256' => ...), or false. */
        foreach ($files as $name => $path) {
            if (!is_file($path) || filesize($path) == 0) { echo "ERROR: No file, or empty file [$path]\n"; return false; }
            echo "  $name: " . number_format(filesize($path)) . " bytes" . (basename($path) !== $name ? " (local [" . basename($path) . "])" : '') . "\n";
        }
        echo "Every file is gzipped, with checksums.sha256.\n";
        if (is_dir($work_dir)) foreach (glob("$work_dir/*") as $old) @unlink($old);
        elseif (!mkdir($work_dir, 0775, true)) { echo "ERROR: Cannot make [$work_dir]\n"; return false; }
        $sha = function ($cmd) { // first word of the command's output: a SHA-256, or ''
            $out = array(); $rc = 0; exec("bash -o pipefail -c " . escapeshellarg($cmd) . " 2>/dev/null", $out, $rc);
            return ($rc == 0 && preg_match('/^([0-9a-f]{64})\b/', (string) @$out[0], $m)) ? $m[1] : '';
        };
        $lines = array(); $sums = array(); $ret = array();
        foreach ($files as $name => $path) {
            if (!($h = $sha("sha256sum " . escapeshellarg($path)))) { echo "ERROR: Cannot get the SHA-256 of [$path]\n"; return false; }
            $sums[$name] = $h; $lines[] = "$h  $name";
            $gz = "$work_dir/$name.gz"; $rc = 0; $out = array();
            exec("gzip -n -9 -c " . escapeshellarg($path) . " > " . escapeshellarg($gz), $out, $rc);
            if ($rc != 0 || !is_file($gz) || filesize($gz) == 0) { echo "ERROR: Cannot gzip [$path]\n"; return false; }
            echo "  $name.gz: " . number_format(filesize($gz)) . " bytes\n";
            $ret["$name.gz"] = $gz;
        }
        $check_file = "$work_dir/checksums.sha256";
        if (file_put_contents($check_file, implode("\n", $lines) . "\n") === false) { echo "ERROR: Cannot write [$check_file]\n"; return false; }
        // check 1: each .gz is a sound gzip file and unzips to exactly the data in checksums.sha256
        foreach ($files as $name => $path) {
            $gz = "$work_dir/$name.gz"; $rc = 0; $out = array();
            exec("gzip -t " . escapeshellarg($gz) . " 2>&1", $out, $rc);
            if ($rc != 0) { echo "ERROR: check 1 failed: [$name.gz] is not a sound gzip file: " . implode(' ', $out) . "\n"; return false; }
            if ($sha("gunzip -c " . escapeshellarg($gz) . " | sha256sum") !== $sums[$name]) { echo "ERROR: check 1 failed: [$name.gz] doesn't unzip to the data in checksums.sha256\n"; return false; }
        }
        echo "Check 1 passed: every .gz unzips to the SHA-256 in checksums.sha256.\n";
        $ret['checksums.sha256'] = $check_file;
        return $ret;
    }
    function zenodo_record_metadata($concept_or_record_id)
    {   /* (Dec 14, 2026) creators, contributors (with their affiliations and ORCIDs), description, license, DOI and title of a Zenodo record's
           latest version (public API), e.g. the source DwCA's record, for a new record's metadata.
           Returns array('creators' => [...], 'contributors' => [...], 'description', 'license' => 'cc-by-4.0', 'doi', 'conceptdoi', 'title', 'id',
           'related_identifiers' => [...] (Dec 29, 2026; as Zenodo gives them, e.g. array('identifier' => '10.5281/zenodo.13321077', 'relation' => 'isDerivedFrom', ...))), or false. */
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        $options = array('resource_id' => 'zenodo', 'expire_seconds' => 0, 'timeout' => 180,
                         'download_attempts' => 3, 'download_wait_time' => 20000000, // 3 tries, 20 seconds apart: Zenodo sometimes answers 503 for a while
                         'user_agent' => 'EOL-Zenodo-connector/1.0', 'validation_regex' => '"conceptrecid"');
        $body = Functions::lookup_with_cache("$domain/api/records/$concept_or_record_id/versions/latest", $options);
        $rec = $body ? json_decode($body, true) : null;
        if (!is_array($rec) || empty($rec['metadata'])) return false;
        $m = $rec['metadata'];
        $people = function ($list, $with_type) { // name + affiliation + orcid (+ type for contributors, e.g. ContactPerson), blanks left out
            $out = array();
            foreach ((array) $list as $c) {
                if (trim((string) ($c['name'] ?? '')) === '') continue;
                $x = array('name' => (string) $c['name']);
                foreach (array('affiliation', 'orcid', 'gnd') as $k) if (trim((string) ($c[$k] ?? '')) !== '') $x[$k] = (string) $c[$k];
                if ($with_type) $x['type'] = trim((string) ($c['type'] ?? '')) ?: 'Other'; // Zenodo requires a type for each contributor
                $out[] = $x;
            }
            return $out;
        };
        $creators     = $people($m['creators'] ?? array(), false);
        $contributors = $people($m['contributors'] ?? array(), true);
        $license = is_array($m['license'] ?? null) ? (string) ($m['license']['id'] ?? '') : (string) ($m['license'] ?? '');
        return array('id' => $rec['id'] ?? null, 'title' => (string) ($m['title'] ?? ''), 'creators' => $creators, 'contributors' => $contributors,
                     'description' => (string) ($m['description'] ?? ''), 'license' => $license, 'keywords' => array_values((array) ($m['keywords'] ?? array())),
                     'doi' => (string) ($rec['doi'] ?? ''), 'conceptdoi' => (string) ($rec['conceptdoi'] ?? ''),
                     'related_identifiers' => array_values(array_filter((array) ($m['related_identifiers'] ?? array()), 'is_array')));
    }
    function zenodo_draft_status($draft_id, $uploads, $options = array())
    {   /* (Dec 14, 2026) a new record's draft left by an earlier run (not published). Returns array('submitted' => bool, 'concept_id', 'record_id',
           'url', 'same' => its files are exactly $uploads (name => local path, by MD5)), or false if it is gone (deleted on Zenodo).
           (Dec 30, 2026) false only when Zenodo says so (HTTP 404 or 410). Any other failure returns null: the draft may still be there, so the
           caller must not make a new one (a stray draft; with "publish", a second record). No answer (HTTP 0), a 5xx or a 429 is tried again,
           up to ZENODO_LOOKUP_TRIES times, waiting 1x, 2x, 3x $zenodo_wait_seconds in between (as download_url_to_file()); another answer
           (e.g. Zenodo's 403 page) is not. Was: false for any failure, so a moment without Zenodo made a new draft. */
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        $tries = self::ZENODO_LOOKUP_TRIES; $wait = $this->zenodo_wait_seconds ?? 10;
        for ($try = 1; ; $try++) {
            [$code, $d] = $this->zenodo_api_request('GET', "$domain/api/deposit/depositions/$draft_id", $token);
            if ($code == 404 || $code == 410) return false; // gone: deleted on Zenodo
            if ($code == 200 && !empty($d['id'])) break;
            $again = ($code == 0 || $code >= 500 || $code == 429) && $try < $tries;
            echo "Cannot read the draft $draft_id on Zenodo (HTTP $code: " . $this->zenodo_error_message($d) . ")"
               . ($again ? ", asking again in " . ($wait * $try) . " s (try $try of $tries)...\n" : ".\n");
            if (!$again) return null;
            if ($wait) sleep($wait * $try);
        }
        $have = array(); foreach ($d['files'] ?? array() as $f) $have[$f['filename'] ?? ''] = strtolower(preg_replace('/^md5:/i', '', (string) ($f['checksum'] ?? '')));
        $want = array(); foreach ($uploads as $name => $path) $want[$name] = md5_file($path);
        ksort($have); ksort($want);
        return array('submitted' => !empty($d['submitted']), 'concept_id' => (string) ($d['conceptrecid'] ?? ''), 'record_id' => $d['record_id'] ?? $d['id'],
                     'url' => $d['links']['html'] ?? "$domain/deposit/$draft_id", 'same' => $have === $want, 'md5s' => $want);
    }
    function attach_zenodo_draft_community($draft_id, $community, $options = array())
    {   /* (Dec 14, 2026) puts a NEW record's draft into the community $community (its slug, e.g. 'traitbank'), as Zenodo's "Select a community"
           on the draft page does. The deposit API's metadata.communities doesn't do it for a new draft (Zenodo still asks to pick one), so it is
           done with Zenodo's (InvenioRDM) review API: a "community-submission" request, status "created", i.e. not sent and nothing published.
           Then the draft is published by submit_zenodo_draft_review(), not by the deposit API's publish. Returns true, or false (says why). */
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        [$code, $c] = $this->zenodo_api_request('GET', "$domain/api/communities/" . rawurlencode($community), $token);
        if ($code != 200 || empty($c['id'])) { echo "ERROR: Cannot find the Zenodo community [$community] (HTTP $code): " . $this->zenodo_error_message($c) . "\n"; return false; }
        $review = $this->zenodo_draft_review($draft_id, $options);
        if ($review && ($review['receiver']['community'] ?? '') === $c['id']) { echo "The draft is already in the community [$community] (request {$review['status']}).\n"; return true; }
        [$code, $res] = $this->zenodo_api_request('PUT', "$domain/api/records/$draft_id/draft/review", $token,
                                                  array('receiver' => array('community' => $c['id']), 'type' => 'community-submission'));
        if ($code != 200) { echo "ERROR: Cannot put the draft in the community [$community] (HTTP $code): " . $this->zenodo_error_message($res) . "\n"; return false; }
        echo "The draft is in the community [$community] (not submitted yet).\n";
        return true;
    }
    function zenodo_draft_review($draft_id, $options = array())
    {   // (Dec 14, 2026) the community request of a draft: array('id', 'status' => created|submitted|accepted|declined|..., 'receiver' => ...), or false if none
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        // only in Zenodo's own format: with "Accept: application/json" Zenodo answers HTTP 500 here
        [$code, $res] = $this->zenodo_api_request('GET', "$domain/api/records/$draft_id/draft/review", $token, null, null, "application/vnd.inveniordm.v1+json");
        return ($code == 200 && !empty($res['id'])) ? $res : false;
    }
    function submit_zenodo_draft_review($draft_id, $message, $options = array())
    {   /* (Dec 14, 2026) "publishes" a new record's draft that is in a community (attach_zenodo_draft_community()): submits it to the community.
           If our account may publish there without review (the community's review policy), Zenodo accepts it at once and the record is
           published; otherwise it waits for a curator to accept it (the record is published then). Returns the request status
           ('accepted' = published, 'submitted' = waiting for a curator), or false. */
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        [$code, $res] = $this->zenodo_api_request('POST', "$domain/api/records/$draft_id/draft/actions/submit-review", $token,
                                                  array('payload' => array('content' => $message, 'format' => 'html')));
        if ($code != 200 && $code != 202) { echo "ERROR: Cannot submit the draft to the community (HTTP $code): " . $this->zenodo_error_message($res) . "\n"; return false; }
        $status = (string) ($res['status'] ?? '');
        if ($status === 'accepted') echo "Submitted to the community and accepted at once: the record is published.\n";
        else echo "Submitted to the community; waiting for a community curator to accept it (status: $status). It is published when accepted.\n";
        return $status;
    }
    function zenodo_deposition($draft_id, $options = array())
    {   // (Dec 14, 2026) a deposition (draft or published) from the deposit API, or false
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        [$code, $d] = $this->zenodo_api_request('GET', "$domain/api/deposit/depositions/$draft_id", $token);
        return ($code == 200 && !empty($d['id'])) ? $d : false;
    }
    function update_zenodo_draft_metadata($draft_id, $metadata, $options = array())
    {   // (Dec 14, 2026) replaces the metadata of an unpublished draft (e.g. a new record's draft from an earlier run). Returns true, or false.
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        [$code, $res] = $this->zenodo_api_request('PUT', "$domain/api/deposit/depositions/$draft_id", $token, array('metadata' => $metadata));
        if ($code != 200) { echo "ERROR: Cannot update the draft's metadata (HTTP $code): " . $this->zenodo_error_message($res) . "\n"; return false; }
        return true;
    }
    function publish_zenodo_draft($draft_id, $concept_id, $md5s, $options = array())
    {   /* (Dec 14, 2026) publishes a draft (CANNOT be undone), then check 3. Returns array('published', 'record_id', 'doi', 'verified'), or false.
           'community' => slug: the draft is submitted to that community (submit_zenodo_draft_review()) instead; if a curator still has to accept it,
           returns array('published' => false, 'submitted' => true) and last_upload_status 'submitted'. */
        $token  = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        $domain = $this->api['domain'] ?? 'https://zenodo.org';
        if (!empty($options['community'])) {
            $review = $this->zenodo_draft_review($draft_id, $options);
            if ($review && ($review['status'] ?? '') === 'submitted') {
                echo "Already submitted to the community, still waiting for a curator to accept it.\n";
                $this->last_upload_status = 'submitted'; return array('published' => false, 'submitted' => true);
            }
            if (!$this->attach_zenodo_draft_community($draft_id, $options['community'], $options)) { $this->last_upload_status = 'error'; return false; }
            $status = $this->submit_zenodo_draft_review($draft_id, (string) ($options['message'] ?? ''), $options);
            if ($status === false) { $this->last_upload_status = 'error'; return false; }
            if ($status !== 'accepted') { $this->last_upload_status = 'submitted'; return array('published' => false, 'submitted' => true); }
            $res = $this->zenodo_deposition($draft_id, $options) ?: array();
        }
        else {
            [$code, $res] = $this->zenodo_api_request('POST', "$domain/api/deposit/depositions/$draft_id/actions/publish", $token);
            if ($code != 202) { echo "ERROR: Publish failed (HTTP $code): " . $this->zenodo_error_message($res) . "\n"; $this->last_upload_status = 'error'; return false; }
        }
        $ret = array('published' => true, 'record_id' => $res['record_id'] ?? $res['id'] ?? $draft_id, 'doi' => $res['doi'] ?? null, 'concept_id' => $concept_id);
        echo "Published: record {$ret['record_id']}" . ($ret['doi'] ? ", DOI {$ret['doi']}" : '') . ", concept ID $concept_id\n" . $this->zenodo_record_links($ret['record_id'], $concept_id);
        $ret['verified'] = $this->verify_published_zenodo_files($concept_id, $md5s, $ret['record_id']);
        $this->last_upload_status = $ret['verified'] ? 'published' : 'error';
        return $ret;
    }
    function create_new_zenodo_record($uploads, $metadata, $options = array())
    {   /* (Dec 14, 2026) a NEW Zenodo record (its own concept ID) with the files $uploads (name on Zenodo => local path) and the deposit
           $metadata (title, upload_type, description, creators, keywords, license, communities, related_identifiers, ...).
           Like upload_new_version_to_zenodo(): check 2 (each uploaded file's MD5 on Zenodo = ours); on a failure before publishing the draft
           is deleted, so nothing half-made is left. 'publish' => false (default): stops at the draft, for review on Zenodo; true: publishes
           (CANNOT be undone), then check 3. 'token', 'domain' as in upload_new_version_to_zenodo().
           Returns array('concept_id', 'draft_id', 'draft_url', 'published', 'record_id', 'doi'), or false. */
        $this->last_upload_status = 'error';
        $publish = !empty($options['publish']);
        $token   = $options['token'] ?? (defined('ZENODO_TOKEN') ? ZENODO_TOKEN : '');
        if (isset($options['domain'])) $this->api['domain'] = $options['domain'];
        $domain  = $this->api['domain'] ?? 'https://zenodo.org';
        if (!$token) { echo "ERROR: No Zenodo token (ZENODO_TOKEN)\n"; return false; }
        $md5s = array();
        foreach ($uploads as $name => $path) {
            if (!is_file($path) || filesize($path) == 0) { echo "ERROR: No file, or empty file [$path]\n"; return false; }
            $md5s[$name] = md5_file($path);
        }
        [$code, $res] = $this->zenodo_api_request('POST', "$domain/api/deposit/depositions", $token, array('metadata' => $metadata));
        if ($code != 201 || empty($res['id'])) { echo "ERROR: Cannot create the new record (HTTP $code): " . $this->zenodo_error_message($res) . "\n"; return false; }
        $draft_id = $res['id'];
        $html     = $res['links']['html'] ?? "$domain/deposit/$draft_id";
        $concept  = (string) ($res['conceptrecid'] ?? '');
        echo "New record draft: $draft_id" . ($concept !== '' ? ", concept ID $concept" : '') . "\n";
        $delete = function ($why) use ($domain, $draft_id, $token, $html) { // remove the unpublished new record after a failure
            echo "ERROR: $why\n";
            [$code] = $this->zenodo_api_request('DELETE', "$domain/api/deposit/depositions/$draft_id", $token);
            echo ($code == 201 || $code == 204) ? "Draft $draft_id deleted, nothing was published.\n"
                                                : "Could not delete draft $draft_id (HTTP $code); delete it by hand: $html\n";
            return false;
        };
        if (!($bucket = $res['links']['bucket'] ?? null)) return $delete("The draft has no upload (bucket) link");
        foreach ($uploads as $name => $path) { // check 2: each file's MD5 on Zenodo
            [$code, $up] = $this->zenodo_upload_file($bucket, $name, $path, $md5s[$name], $token); // (Dec 22, 2026) tried again after a 5xx
            if ($code != 200 && $code != 201) return $delete("Upload of [$name] failed (HTTP $code): " . $this->zenodo_error_message($up));
            if (strtolower((string) ($up['checksum'] ?? '')) !== "md5:" . $md5s[$name]) return $delete("Uploaded [$name] has the wrong checksum [" . ($up['checksum'] ?? 'none') . "], expected [md5:" . $md5s[$name] . "]");
            echo "Uploaded [$name] (" . number_format(filesize($path)) . " bytes, md5 verified)\n";
        }
        echo "Check 2 passed: every file on the draft has our MD5.\n";
        // (Dec 14, 2026) 'community' => slug: the draft is put in that community (Zenodo ignores metadata.communities for a new draft)
        if (!empty($options['community']) && !$this->attach_zenodo_draft_community($draft_id, $options['community'], $options))
            echo "WARNING: pick the community by hand on the draft page: $html\n";
        $ret = array('concept_id' => $concept, 'draft_id' => $draft_id, 'draft_url' => $html, 'published' => false, 'record_id' => null, 'doi' => null);
        if (!$publish) {
            echo "Draft ready for review, NOT published: $html\n";
            $this->last_upload_status = 'draft';
            return $ret;
        }
        if (!empty($options['community'])) { // submitted to the community: published now, or when a curator accepts it
            $p = $this->publish_zenodo_draft($draft_id, $concept, $md5s, $options);
            if (!$p) { echo "The draft was kept: $html\n"; return false; }
            return array_merge($ret, $p);
        }
        [$code, $res] = $this->zenodo_api_request('POST', "$domain/api/deposit/depositions/$draft_id/actions/publish", $token);
        if ($code != 202) { echo "ERROR: Publish failed (HTTP $code): " . $this->zenodo_error_message($res) . "\nThe draft was kept: $html\n"; return false; }
        $ret['published'] = true;
        $ret['record_id'] = $res['record_id'] ?? $res['id'] ?? $draft_id;
        $ret['doi']       = $res['doi'] ?? null;
        if ($concept === '') $ret['concept_id'] = $concept = (string) ($res['conceptrecid'] ?? '');
        echo "Published: record " . $ret['record_id'] . ($ret['doi'] ? ", DOI " . $ret['doi'] : '') . ", concept ID $concept\n" . $this->zenodo_record_links($ret['record_id'], $concept);
        $this->last_upload_status = 'published';
        $ret['verified'] = $this->verify_published_zenodo_files($concept, $md5s, $ret['record_id']);
        if (!$ret['verified']) $this->last_upload_status = 'error';
        return $ret;
    }
    static function auto_upload_line($tool, $record_id = null)
    {   // the line our tools add at the bottom of a new Zenodo version's description, e.g.
        // <p>-(auto uploaded by <code>Terms Maintenance</code> 11-20-2026)-</p>   (date in UTC, as publication_date)
        // (Dec 21, 2026) with $record_id, the version it signs: <p>-(auto uploaded by <code>TraitBank Maintenance</code> 12-21-2026, record 25301234)-</p>
        $rec = ($record_id !== null && (string) $record_id !== '') ? ", record " . (int) $record_id : '';
        return "<p>-(auto uploaded by <code>" . htmlspecialchars($tool, ENT_QUOTES) . "</code> " . gmdate("m-d-Y") . "$rec)-</p>";
    }
    static function add_auto_upload_line($description, $tool, $record_id = null)
    {   /* $description (Zenodo's HTML) + auto_upload_line($tool) at the bottom, whether the description is blank or not (Nov 20, 2026).
           The lines of earlier uploads are kept (each new version copies the previous description), so it keeps a history;
           only the same line twice in a row (same tool, same day, e.g. a re-run reusing an open draft) isn't added again.
           (Dec 21, 2026) $record_id: see auto_upload_line(). */
        $line = self::auto_upload_line($tool, $record_id);
        $desc = rtrim($description);
        if (trim(strip_tags(html_entity_decode($desc), '<img>')) === '') return $line; // blank, or only empty tags such as <p></p>
        if (substr($desc, -strlen($line)) === $line) return $desc;
        return $desc . "\n" . $line;
    }
    const DM_ZENODO_TOOL = 'TraitBank Maintenance'; // (Dec 21, 2026) signs our processed versions of the Data Managers' datasets (upload_DMTraits_2Zenodo)
    static function last_auto_upload_line($description)
    {   /* (Dec 21, 2026) the last "-(auto uploaded by ...)-" line of a description (Zenodo's HTML, or the text in TraitBank_datasets.csv):
           array('tool' => 'TraitBank Maintenance', 'date' => '12-21-2026', 'record' => '25301234' or ''), or null if it has none. */
        $text = html_entity_decode(strip_tags((string) $description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!preg_match_all('/-\(auto uploaded by\s+(.+?)\s+(\d{2}-\d{2}-\d{4})(?:,\s*record\s+(\d+))?\)-/', $text, $m, PREG_SET_ORDER)) return null;
        $last = end($m);
        return array('tool' => trim($last[1]), 'date' => $last[2], 'record' => (string) ($last[3] ?? ''));
    }
    static function version_is_ours($description, $record_id)
    {   /* (Dec 21, 2026) is the version $record_id (its description $description) one our script uploaded as a processed version of a Data
           Managers' dataset? Yes only if its LAST "auto uploaded by" line is ours (DM_ZENODO_TOOL) and names this same record.
           A version made from ours by someone else (Katja, a Data Manager) copies our line, with the older record's number: not ours,
           so the script processes it again. Uses Zenodo only, so the answer is the same on every machine. */
        $last = self::last_auto_upload_line($description);
        return $last !== null && $last['tool'] === self::DM_ZENODO_TOOL && $last['record'] !== '' && $last['record'] === (string) $record_id;
    }
    static function draft_files_after_upload($latest_files, $remove, $md5s)
    {   /* (Jan 2, 2027) the files (name => md5) a new-version draft has once this run's uploads are done: the latest version's ($latest_files,
           Zenodo's 'key' and 'checksum'), minus $remove ('remove_files', unless uploaded), with $md5s (name => md5) added or replacing. */
        $md5 = fn($s) => strtolower(preg_replace('/^md5:/i', '', (string) $s));
        $out = array();
        foreach ((array) $latest_files as $f) $out[(string) ($f['key'] ?? '')] = $md5($f['checksum'] ?? '');
        foreach ((array) $remove as $old) if (!isset($md5s[$old])) unset($out[$old]);
        foreach ($md5s as $name => $m) $out[$name] = strtolower((string) $m);
        ksort($out);
        return $out;
    }
    private function find_untouched_zenodo_draft($domain, $token, $concept_id, $latest, $tries = 1, $ours = null, &$is_ours = null)
    {   // the open (unpublished) draft of $concept_id in our Zenodo account, only if nobody has changed its files yet,
        // i.e. it has exactly the files of the latest published version ($latest from get_zenodo_info_using_conceptID()). Returns its API url, or false.
        // (Jan 2, 2027) or it has exactly $ours (name => md5, draft_files_after_upload()): this run's files, uploaded by a run before
        // (e.g. the same command without "publish"). Then $is_ours = true, and the caller doesn't upload them again.
        $is_ours = false;
        // (Dec 21, 2026) $tries: how many times to look while none is listed (or the list can't be read), $this->zenodo_wait_seconds apart:
        // a draft Zenodo has just made can take a while to show in the list. On Dec 21 a "new version" request took about 50 s; the draft
        // it made wasn't found at once, so the master was not uploaded and the draft was left (it was reused by the next run).
        for ($try = 1; ; $try++) {
            [$code, $res] = $this->zenodo_api_request('GET', "$domain/api/deposit/depositions?status=draft&sort=mostrecent&size=100", $token);
            $drafts = ($code == 200 && is_array($res)) ? array_values(array_filter($res, fn($d) => (string) ($d['conceptrecid'] ?? '') === (string) $concept_id && empty($d['submitted']))) : array();
            if ($drafts || $try >= $tries) break;
            echo ($code == 200 && is_array($res) ? "No open draft of [$concept_id] listed yet" : "Cannot list our Zenodo drafts yet (HTTP $code)")
               . ", looking again in " . $this->zenodo_wait_seconds . " s (try $try of $tries)...\n";
            if ($this->zenodo_wait_seconds) sleep($this->zenodo_wait_seconds);
        }
        if ($code != 200 || !is_array($res)) { echo "Cannot list our Zenodo drafts (HTTP $code): " . $this->zenodo_error_message($res) . "\n"; return false; }
        if (!$drafts) { echo "No open draft of [$concept_id] found.\n"; return false; }
        if (count($drafts) > 1) { echo "More than one open draft of [$concept_id]: " . implode(', ', array_column($drafts, 'id')) . ". Discard the extra ones on Zenodo.\n"; return false; }
        $url = $drafts[0]['links']['self'] ?? "$domain/api/deposit/depositions/{$drafts[0]['id']}";
        [$code, $d] = $this->zenodo_api_request('GET', $url, $token); // the list leaves out the files
        if ($code != 200 || empty($d['id'])) { echo "Cannot get the open draft {$drafts[0]['id']} (HTTP $code): " . $this->zenodo_error_message($d) . "\n"; return false; }
        $html = $d['links']['html'] ?? "$domain/deposit/{$d['id']}";
        $md5 = fn($s) => strtolower(preg_replace('/^md5:/i', '', (string) $s));
        $have = array(); foreach ($d['files'] ?? array() as $f)  $have[$f['filename'] ?? ''] = $md5($f['checksum'] ?? '');
        $want = array(); foreach ($latest['files'] as $f)         $want[$f['key'] ?? '']      = $md5($f['checksum'] ?? '');
        ksort($have); ksort($want);
        if ($ours !== null) { // (Jan 2, 2027) the draft of a run before, with this run's files
            $o = array(); foreach ((array) $ours as $n => $m) $o[(string) $n] = strtolower((string) $m);
            ksort($o);
            if ($have === $o) { $is_ours = true; echo "Reusing the open draft {$d['id']} (created {$d['created']}): it already has this run's files, from a run before: $html\n"; return $url; }
        }
        if ($have !== $want) { echo "The open draft {$d['id']} has been changed (its files differ from the latest version" . ($ours !== null ? " and from this run's" : '') . "), so it was not touched: $html\nFinish or discard it on Zenodo, then run again.\n"; return false; }
        echo "Reusing the open draft {$d['id']}, unchanged since it was created ({$d['created']}): $html\n";
        return $url;
    }
    private static function leftover_draft_note($domain)
    {   // (Dec 21, 2026) after a failed "new version": Zenodo may have made the draft anyway. It isn't a problem: the next run finds it
        // and reuses it, as long as nobody has changed its files.
        return "NOTE: Zenodo may have made a new-version draft anyway (see $domain/me/uploads). Leave it: the next run reuses it, "
             . "if its files are still those of the latest version (or already this run's). Run the same command again.\n";
    }
    private function zenodo_record_dates($domain, $record_id, $token)
    {   /* (Dec 1, 2026) the Dates of a published record, complete, in the deposit API's form: array(array('start', 'end', 'type'[, 'description'])).
           The deposit API leaves the date out of single-day entries: FishBase's "Created 2017-09-27" comes back as {"type": "created"},
           so it was dropped as empty, and lost from FishBase's Nov 23, 2026 version (record 24477264). Zenodo's own (InvenioRDM) format
           has it: {"date": "2017-09-27", "type": {"id": "created"}}; a range is "2017-09-27/2018-01-01".
           Returns false if the record can't be read (then the draft's dates are used, as before).
           (Dec 22, 2026) a server error (5xx) or no answer is tried again, up to ZENODO_LOOKUP_TRIES times, 10, 20, 30 s apart, as the
           latest-version lookup: this read failed once for Cultivation and Use (record 24841395, which had no Dates, so nothing was lost). */
        $tries = self::ZENODO_LOOKUP_TRIES; $wait = $this->zenodo_wait_seconds ?? 10;
        for ($try = 1; ; $try++) {
            [$code, $res] = $this->zenodo_api_request('GET', "$domain/api/records/$record_id", $token, null, null, "application/vnd.inveniordm.v1+json");
            if (($code == 200 && isset($res['metadata'])) || ($code >= 400 && $code < 500) || $try >= $tries) break;
            echo "Zenodo didn't answer (HTTP $code) for the Dates of record $record_id (try $try of $tries): asking again in " . ($wait * $try) . " s...\n";
            if ($wait) sleep($wait * $try);
        }
        if ($code != 200 || !isset($res['metadata'])) return false;
        $dates = array();
        foreach ((array) ($res['metadata']['dates'] ?? array()) as $d) {
            $type = is_array($d['type'] ?? null) ? (string) ($d['type']['id'] ?? '') : (string) ($d['type'] ?? '');
            $when = trim((string) ($d['date'] ?? ''));
            if ($type === '') continue;
            $parts = explode('/', $when, 2);
            $x = array('start' => $parts[0], 'end' => $parts[1] ?? $parts[0], 'type' => $type);
            if (trim((string) ($d['description'] ?? '')) !== '') $x['description'] = (string) $d['description'];
            $dates[] = $x;
        }
        return $dates;
    }
    private function zenodo_upload_file($bucket, $name, $path, $md5, $token)
    {   /* (Dec 22, 2026) uploads one file into a draft's bucket. A server error (5xx) or no answer (HTTP 0: no connection, or one of the
           upload's own limits in zenodo_api_request()) is tried again, up to ZENODO_LOOKUP_TRIES times, 10, 20, 30 s apart; a 4xx is not.
           TRY plant traits' Traits.tsv.gz (5.9 MB) was all sent, then Zenodo's gateway answered "504 Gateway Time-out": the draft was
           discarded. Before each new try the bucket is read: if Zenodo has the file with our MD5 after all, it isn't sent again.
           Returns array(HTTP code, response) as zenodo_api_request(); the caller checks the MD5 in the response, as before. */
        $tries = self::ZENODO_LOOKUP_TRIES; $wait = $this->zenodo_wait_seconds ?? 10;
        for ($try = 1; ; $try++) {
            [$code, $res] = $this->zenodo_api_request('PUT', "$bucket/" . rawurlencode($name), $token, null, $path);
            if ($code == 200 || $code == 201 || ($code >= 400 && $code < 500) || $try >= $tries) return array($code, $res);
            echo "Zenodo didn't answer (HTTP $code" . ($code == 0 ? ": " . ($res['message'] ?? '') : '') . ") for the upload of [$name] (try $try of $tries): asking again in " . ($wait * $try) . " s...\n";
            if ($wait) sleep($wait * $try);
            [$c, $listing] = $this->zenodo_api_request('GET', $bucket, $token);
            if ($c == 200) foreach ((array) ($listing['contents'] ?? array()) as $o) {
                if (($o['key'] ?? '') === $name && strtolower((string) ($o['checksum'] ?? '')) === "md5:$md5") {
                    echo "  Zenodo has [$name] with our MD5 after all: not sent again\n";
                    return array(200, $o);
                }
            }
        }
    }
    private function zenodo_api_request($method, $url, $token, $json = null, $upload_file = null, $accept = "application/json")
    {   // Zenodo REST call; the token goes in the Authorization header only (never in the URL). Returns array(HTTP code, decoded JSON body).
        $headers = array("Authorization: Bearer $token", "Accept: $accept");
        $ch = curl_init($url);
        $opts = array(CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                      CURLOPT_USERAGENT => "EOL-Zenodo-connector/1.0", // Zenodo returns HTTP 403 when User-Agent is empty
                      CURLOPT_CONNECTTIMEOUT => 60, CURLOPT_TIMEOUT => 0,  // no limit, uploads can be large
                      CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2);
        if ($json !== null) {
            $headers[] = "Content-Type: application/json";
            $opts[CURLOPT_POSTFIELDS] = json_encode($json);
        }
        if ($upload_file !== null) { // stream the file, so large files aren't loaded into memory
            $fp = fopen($upload_file, "r");
            $size = filesize($upload_file);
            $headers[] = "Content-Type: application/octet-stream";
            $headers[] = "Expect:"; // no "100-continue" round trip: send the file at once, as `curl --upload-file` did for our earlier big uploads
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fp;
            $opts[CURLOPT_INFILESIZE] = $size;
            // (Nov 23, 2026) HTTP/1.1 for the file: over HTTP/2 (libcurl's default), 38 MB went at about 35 KB/s for 18 minutes,
            // then Zenodo's front server answered "400 Bad request". Our earlier big uploads (curl --upload-file) worked.
            $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
            $opts[CURLOPT_UPLOAD_BUFFERSIZE] = 1024 * 1024;
            // (Dec 9, 2026) two limits, checked in the progress function below (was curl's LOW_SPEED: less than 10 KB/s for 120 s, which
            // also counted the wait for Zenodo's answer after the whole file was sent: Botany Literature's traits.tsv.zip, 3.6 MB, was sent
            // in 1 second, then Zenodo took over 2 minutes to answer and the upload was cut off):
            //   - while sending: a stalled upload fails within 2 minutes, instead of hanging (less than 10 KB/s for 120 s);
            //   - once the whole file is sent: Zenodo has up to 10 minutes to answer (it checks and stores the file first).
            $t0 = microtime(true); $last = array('pct' => -10, 't' => $t0);
            $win = array('t' => $t0, 'bytes' => 0); $sent_at = null;
            $opts[CURLOPT_NOPROGRESS] = false;
            $opts[CURLOPT_XFERINFOFUNCTION] = function ($ch, $dl_total, $dl_now, $ul_total, $ul_now) use ($size, $t0, &$last, &$win, &$sent_at, &$abort_reason) {
                if ($size <= 0) return 0;
                $now = microtime(true);
                if ($ul_now < $size) { // still sending
                    if ($now - $win['t'] >= 120) {
                        if (($ul_now - $win['bytes']) / ($now - $win['t']) < 10240) { $abort_reason = "Operation too slow while sending: less than 10 KB/s for 120 seconds"; return 1; }
                        $win = array('t' => $now, 'bytes' => $ul_now);
                    }
                }
                else { // all sent: waiting for Zenodo's answer
                    if ($sent_at === null) { $sent_at = $now; echo "  all " . number_format($size) . " bytes sent; waiting for Zenodo's answer (up to 10 minutes)...\n"; }
                    elseif ($now - $sent_at > 600) { $abort_reason = "Zenodo didn't answer within 10 minutes after the whole file was sent"; return 1; }
                    return 0;
                }
                $pct = (int) floor(100 * $ul_now / $size); $now = microtime(true);
                if ($pct >= $last['pct'] + 10 || ($now - $last['t'] >= 60 && $ul_now < $size)) {
                    $secs = max(0.001, $now - $t0);
                    echo "  uploaded " . number_format($ul_now) . " of " . number_format($size) . " bytes ($pct%), " . number_format($ul_now / 1024 / $secs) . " KB/s, " . round($secs) . " s\n";
                    $last = array('pct' => $pct - $pct % 10, 't' => $now);
                }
                return 0;
            };
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $body  = curl_exec($ch);
        $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (isset($fp)) fclose($fp);
        if ($body === false) return array(0, array('message' => "connection failed: " . (!empty($abort_reason) ? $abort_reason : $error)));
        $data = json_decode($body, true);
        return array($code, is_array($data) ? $data : array('message' => substr(trim($body), 0, 300)));
    }
    private function zenodo_error_message($res)
    {   // e.g. {"status": 400, "message": "...", "errors": [{"field": "metadata.title", "message": "..."}]}
        $msg = (string) ($res['message'] ?? 'no message');
        foreach ($res['errors'] ?? array() as $e) $msg .= " | " . (isset($e['field']) ? $e['field'] . ": " : '') . (is_array($e['messages'] ?? null) ? implode('; ', $e['messages']) : ($e['message'] ?? ''));
        return $msg;
    }
    protected function download_url_to_file($url, $dest) // protected: also used by ReferenceMaintenanceAPI::compare_master_with_zenodo()
    {   /* (Dec 21, 2026) a server error (5xx, e.g. Zenodo's "504 Gateway Timeout") or no answer (HTTP 0) is tried again, up to
           ZENODO_LOOKUP_TRIES times, waiting 1x, 2x, 3x $zenodo_wait_seconds in between (10, 20, 30 s): a 504 for a moment stopped Corals'
           local copy right after its version was published. A 4xx answer (e.g. 404, 403) is not tried again. */
        $tries = self::ZENODO_LOOKUP_TRIES; $wait = $this->zenodo_wait_seconds ?? 10;
        for ($try = 1; ; $try++) {
            $status = $this->download_url_to_file_once($url, $dest);
            if ($status === true) return true;
            if ($status === false || ($status >= 400 && $status < 500) || $try >= $tries) return false;
            $what = preg_match('~/files/([^/?]+)~', $url, $m) ? $m[1] : $url; // e.g. Traits.tsv
            echo "Zenodo didn't answer (HTTP $status) for [$what] (try $try of $tries): asking again in " . ($wait * $try) . " s...\n";
            if ($wait) sleep($wait * $try);
        }
    }
    private function download_url_to_file_once($url, $dest)
    {   // download to a .part file first, so an interrupted download is never mistaken for a complete file.
        // Returns true, the HTTP status of a failed download (0: no answer), or false when the file can't be written
        // (Dec 23, 2026) compressed transfer: CURLOPT_ENCODING '' asks the server for gzip (or another encoding curl supports) and curl
        // unzips it as it arrives, so the saved file is byte for byte the server's file (same MD5). Zenodo gzips text files on the way:
        // a 4.2 MB Traits.tsv came in 0.4 MB (16.7 s -> 2.6 s). An already gzipped file (sources.tsv.gz) arrives unchanged too.
        // $this->last_download: bytes transferred and seconds of the last download (for logs and tests).
        $part = $dest . ".part";
        if (!($fp = fopen($part, "w"))) {
            echo "Cannot write to [$part]\n";
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_USERAGENT      => "EOL-Zenodo-connector/1.0", // Zenodo returns HTTP 403 when User-Agent is empty
            CURLOPT_CONNECTTIMEOUT => 60,
            CURLOPT_TIMEOUT        => 0, // no limit, archives can be large
            CURLOPT_ENCODING       => '', // (Dec 23, 2026) compressed transfer, see above
        ]);
        $ok     = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error  = curl_error($ch);
        $this->last_download = array('bytes_transferred' => (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD), 'seconds' => round((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME), 1));
        curl_close($ch);
        fclose($fp);

        if (!$ok || $status !== 200) {
            if (is_file($part)) unlink($part);
            echo "Download failed (HTTP $status) [$url]: $error\n";
            return (int) $status;
        }
        return rename($part, $dest);
    }
    function unzip_zenodo_zip_file($zip_file, $folder_name = null)
    {   // e.g. TB_files/23067562.zip -> TB_files/23067562_Bioc_and_Natu_Prod/input_files/
        // $folder_name: defaults to the zip's name without .zip, e.g. TB_files/23067562/input_files/
        if (!is_file((string) $zip_file)) {
            echo "Zip file not found [$zip_file]\n";
            return false;
        }
        $folder_name = $folder_name ?? pathinfo($zip_file, PATHINFO_FILENAME);
        $dest_dir    = dirname($zip_file) . "/$folder_name/input_files/";
        $concept_id  = pathinfo($zip_file, PATHINFO_FILENAME); // zip is named by concept ID, e.g. 22776838.zip

        $saved = $this->set_aside_protected_files($concept_id, $dest_dir);
        $ret = $this->extract_zenodo_zip_fresh($zip_file, $folder_name, $dest_dir);
        if ($ret) $this->unzip_zipped_zenodo_files($concept_id, $dest_dir); // (Dec 7, 2026) e.g. sources.tsv.zip -> sources.tsv
        if ($ret && !$this->unzip_gz_data_files($dest_dir)) $ret = false; // (Dec 21, 2026) e.g. our processed Traits.tsv.gz -> Traits.tsv
        $this->rename_old_zenodo_files($concept_id, $dest_dir);
        $this->restore_protected_files($saved, $dest_dir, $concept_id); // also after a failed extraction
        return $ret;
    }
    private function extract_zenodo_zip_fresh($zip_file, $folder_name, $dest_dir)
    {   // part of unzip_zenodo_zip_file()
        // always start fresh: delete the destination folder and its contents, then extract
        if (is_dir($dest_dir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dest_dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dest_dir);
        }
        if (!mkdir($dest_dir, 0775, true)) {
            echo "Cannot create folder [$dest_dir]\n";
            return false;
        }

        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            if (($res = $zip->open($zip_file)) !== true) {
                echo "Cannot open zip file [$zip_file], ZipArchive error code: $res\n";
                return false;
            }
            $ok = $zip->extractTo($dest_dir);
            $count = $zip->numFiles;
            $zip->close();
        }
        else { // PHP zip extension not installed (e.g. our Docker container), use the unzip command instead
            exec("unzip -o -q " . escapeshellarg($zip_file) . " -d " . escapeshellarg($dest_dir) . " 2>&1", $output, $exit_code);
            $ok = ($exit_code === 0);
            if (!$ok) echo implode("\n", $output) . "\n";
            $count = iterator_count(new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dest_dir, \FilesystemIterator::SKIP_DOTS)));
        }

        if (!$ok) {
            echo "Failed to extract [$zip_file] to [$dest_dir]\n";
            return false;
        }

        // make extracted files readable by everyone (zip may store them as rw-------)
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dest_dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if ($item->isLink()) continue;
            chmod($item->getPathname(), $item->isDir() ? 0755 : 0644);
        }
        echo "Extracted $count file(s) to [$folder_name/input_files/]\n";
        return $dest_dir;
    }
    static function traitbank_group($concept_id, $keywords = array())
    {   // (Dec 14, 2026) which of the traitbank community's 3 groups a record is in: 'special', 'from_dwca' or 'data_managers' (see SPECIAL_DATASETS)
        if (isset(self::SPECIAL_DATASETS[(int) $concept_id])) return 'special';
        if (in_array(self::DWCA_KEYWORD, (array) $keywords, true)) return 'from_dwca';
        return 'data_managers';
    }
    function generate_Zenodo_TraitBank_datasets_inCSV()
    {   // saves all datasets (latest versions) of the Zenodo 'traitbank' community to TB_files/TraitBank_datasets.csv
        $domain  = $this->api['domain'] ?? 'https://zenodo.org';
        $url     = "{$domain}/api/communities/traitbank/records?q=&sort=newest&size=25&page=1"; // 25 = max page size without an access token
        $options = array('user_agent' => 'EOL-Zenodo-connector/1.0', // Zenodo returns HTTP 403 when User-Agent is empty
                         'timeout' => 60*3, 'download_attempts' => 2, 'download_wait_time' => 1000000);

        // Step 1: fetch all pages, following links.next
        $hits = array();
        while ($url) {
            $data = json_decode((string) Functions::get_remote_file($url, $options), true);
            if (!isset($data['hits']['hits'])) {
                echo "ERROR: Cannot get TraitBank community records [$url]\n";
                return false; // existing CSV is left untouched
            }
            $hits = array_merge($hits, $data['hits']['hits']);
            $url  = $data['links']['next'] ?? null;
        }

        // Step 2: one row per dataset, keyed by the permanent headers
        $rows = array();
        foreach ($hits as $h) {
            $m = $h['metadata'] ?? array();
            $creators = array();
            foreach ($m['creators'] ?? array() as $c) {
                $creators[] = $c['name'] . (!empty($c['affiliation']) ? " ({$c['affiliation']})" : '');
            }
            $related = array();
            foreach ($m['related_identifiers'] ?? array() as $r) {
                $related[] = ($r['relation'] ?? '') . ':' . ($r['scheme'] ?? '') . ':' . ($r['identifier'] ?? '');
            }
            $files = $h['files'] ?? array();
            $rows[] = array(
                'concept_id'          => $h['conceptrecid'] ?? '',
                'record_id'           => $h['id'] ?? '',
                'title'               => $m['title'] ?? '',
                'version'             => $m['version'] ?? '',
                'publication_date'    => $m['publication_date'] ?? '',
                'created'             => $h['created'] ?? '',
                'updated'             => $h['updated'] ?? '',
                'doi'                 => $h['doi'] ?? '',
                'concept_doi'         => $h['conceptdoi'] ?? '',
                'resource_type'       => $m['resource_type']['type'] ?? '',
                'access_right'        => $m['access_right'] ?? '',
                'license'             => $m['license']['id'] ?? '',
                'creators'            => implode('; ', $creators),
                'related_identifiers' => implode('; ', $related),
                'file_count'          => count($files),
                'file_names'          => implode('; ', array_column($files, 'key')),
                'total_size_bytes'    => array_sum(array_column($files, 'size')),
                'record_url'          => $h['links']['self_html'] ?? '',
                'concept_url'         => $h['links']['parent_html'] ?? '',
                'archive_url'         => $h['links']['archive'] ?? '',
                'views'               => $h['stats']['views'] ?? '',
                'unique_views'        => $h['stats']['unique_views'] ?? '',
                'downloads'           => $h['stats']['downloads'] ?? '',
                'unique_downloads'    => $h['stats']['unique_downloads'] ?? '',
                'description'         => html_entity_decode(strip_tags($m['description'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'keywords'            => implode('; ', (array) ($m['keywords'] ?? array())),
                'group'               => self::traitbank_group($h['conceptrecid'] ?? '', $m['keywords'] ?? array())); // (Dec 14, 2026)
        }

        // Step 3: write to a .tmp file, then replace the real CSV
        $dir  = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/";
        $file = $dir . "TraitBank_datasets.csv";
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            echo "Cannot create folder [$dir]\n";
            return false;
        }
        if (!($fh = fopen($file . ".tmp", "w"))) {
            echo "Cannot write to [$file.tmp]\n";
            return false;
        }
        // fputcsv quotes fields containing commas/quotes; escape '' = standard CSV (RFC 4180) double-quote escaping
        fputcsv($fh, self::TRAITBANK_DATASETS_CSV_HEADERS, ',', '"', '');
        foreach ($rows as $row) {
            $values = array();
            foreach (self::TRAITBANK_DATASETS_CSV_HEADERS as $col) { // column order always follows the headers
                $values[] = trim(preg_replace('/\s+/u', ' ', (string) ($row[$col] ?? ''))); // no newlines inside a field: one dataset per line
            }
            fputcsv($fh, $values, ',', '"', '');
        }
        fclose($fh);
        rename($file . ".tmp", $file);
        chmod($file, 0644);
        $by = array_count_values(array_column($rows, 'group'));
        echo "Saved " . count($rows) . " datasets to [TraitBank_datasets.csv]: Data Managers' " . ($by['data_managers'] ?? 0) . ", special (Sources, Terms, Hierarchy) "
           . ($by['special'] ?? 0) . ", from DwCA (keyword \"" . self::DWCA_KEYWORD . "\") " . ($by['from_dwca'] ?? 0) . "\n";
        return $file;
    }
    function refresh_all_TraitBank_datasets()
    {   /* Refreshes our local copies (TB_files/[concept_id]_[title]/input_files/) of all datasets of the Zenodo 'traitbank' community,
           i.e. the files found by get_generic_file_path($concept_id, 'traits|taxon|occurrences|...').
        A dataset is downloaded only if our copy is older than Zenodo's latest version, or missing; otherwise it is skipped.
        Default: community datasets only. $this->param options:
            'include_Terms_YN'      => 1: also Terms (22776577)
            'include_References_YN' => 1: also References (22776838). Our master sources.tsv is kept; Zenodo's copy is saved beside it
                                          and a merge is suggested if it has changes we don't (see merge_zenodo_references)
            'dry_run_YN'            => 1: only report which datasets are up to date / outdated / missing; download nothing
            'only'                  => refresh only these, e.g. "Terms", "References", "23066982", or several: "Terms,References"
                                       (names: Terms, References, DH; or any concept_id of the community). The include_ options are then ignored.
        DH (22776209) is never included, unless named in 'only'.
        (Dec 14, 2026) The records with the keyword "TraitBank from DwCA" (group 'from_dwca', see traitbank_group()) are never included: we make
        their files from the legacy DwCAs and upload them; they are not Data Managers' datasets to download and process.
        Returns array('up to date' => [...], 'refreshed' => [...], 'failed' => [...], 'outdated' => [...] (dry run only)), or false. */
        $main = array('Terms' => 22776577, 'References' => 22776838, 'DH' => 22776209);
        $skip = array($main['DH']);
        if (empty($this->param['include_Terms_YN']))      $skip[] = $main['Terms'];
        if (empty($this->param['include_References_YN'])) $skip[] = $main['References'];
        $dry_run = !empty($this->param['dry_run_YN']);
        $only = array(); // concept_ids; empty = all, except $skip
        if (!empty($this->param['only'])) {
            $names = array_change_key_case($main, CASE_LOWER);
            foreach (preg_split('/\s*,\s*/', trim(implode(',', (array) $this->param['only']))) as $item) {
                if ($item === '') continue;
                if (isset($names[strtolower($item)])) $only[] = $names[strtolower($item)];
                elseif (ctype_digit($item))          $only[] = (int) $item;
                else { echo "ERROR: Unknown dataset in 'only' [$item]; use Terms, References, DH or a concept_id\n"; return false; }
            }
        }

        // 1. dataset list, always fresh from Zenodo
        if (!($csv = $this->generate_Zenodo_TraitBank_datasets_inCSV())) { echo "ERROR: Cannot get the TraitBank datasets list from Zenodo\n"; return false; }
        $from_dwca = 0;
        $datasets = array(); // concept_id => array(record_id, title)
        $fh = fopen($csv, "r");
        $fields = fgetcsv($fh, 0, ',', '"', '');
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $rec = array_combine($fields, array_pad($row, count($fields), ''));
            if (($rec['group'] ?? '') === 'from_dwca') { // (Dec 14, 2026)
                if (in_array((int) $rec['concept_id'], $only)) { echo "ERROR: [{$rec['concept_id']} {$rec['title']}] is a \"" . self::DWCA_KEYWORD . "\" record: made by process_legacy_dwca.php, not downloaded here.\n"; fclose($fh); return false; }
                $from_dwca++; continue;
            }
            if ($only ? !in_array((int) $rec['concept_id'], $only) : in_array((int) $rec['concept_id'], $skip)) continue;
            $datasets[$rec['concept_id']] = array('record_id' => (string) $rec['record_id'], 'title' => $rec['title']);
        }
        fclose($fh);
        if ($from_dwca) echo "Left out: $from_dwca \"" . self::DWCA_KEYWORD . "\" record(s) (made from legacy DwCAs by process_legacy_dwca.php; not Data Managers' datasets)\n";
        if ($missing = array_diff($only, array_map('intval', array_keys($datasets)))) {
            echo "ERROR: Not in the TraitBank community on Zenodo: [" . implode("], [", $missing) . "]. Nothing was downloaded.\n";
            return false;
        }
        echo "\nTraitBank datasets to refresh: " . count($datasets) . ($dry_run ? " (dry run, nothing is downloaded)" : '') . "\n";

        // 2. compare each local copy with Zenodo's latest version; download only the outdated or missing ones
        $ret = array('up to date' => array(), 'refreshed' => array(), 'failed' => array());
        if ($dry_run) $ret['outdated'] = array();
        $dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/";
        foreach ($datasets as $concept_id => $d) {
            $label       = "$concept_id {$d['title']}";
            $record_file = $dir . "$concept_id.record_id";
            $local       = is_file($record_file) ? trim(file_get_contents($record_file)) : '';
            $input_dir   = $dir . $this->get_dataset_folder_name($concept_id, $d['title']) . "/input_files/";
            $has_files   = is_dir($input_dir) && count(scandir($input_dir)) > 2;
            if ($local === $d['record_id'] && $has_files) {
                echo "Up to date: [$label] (record $local)\n";
                $ret['up to date'][] = $label;
                continue;
            }
            $why = !$local ? "not downloaded yet" : ($local !== $d['record_id'] ? "local copy is record $local, Zenodo's latest is {$d['record_id']}" : "no files in input_files/");
            if ($dry_run) { echo "Outdated:   [$label] ($why)\n"; $ret['outdated'][] = $label; continue; }

            echo "\n--- Refreshing [$label] ($why) ---\n";
            $this->input_dir = null;
            $this->get_zenodo_info_using_conceptID($concept_id, 0); // fresh record info, so do_zenodo_stuff() below doesn't use a cached older version
            $this->do_zenodo_stuff($concept_id);                   // note: exits on a fatal download error
            $now = is_file($record_file) ? trim(file_get_contents($record_file)) : '';
            if ($now === $d['record_id'] && $this->input_dir && count(scandir($this->input_dir)) > 2) $ret['refreshed'][] = $label;
            else { echo "ERROR: [$label] is still not at the latest version ({$d['record_id']})\n"; $ret['failed'][] = $label; }
        }

        // 3. summary
        echo "\n=== Summary ===\n";
        foreach ($ret as $status => $labels) echo str_pad($status . ':', 12) . count($labels) . ($labels ? "\n    " . implode("\n    ", $labels) : '') . "\n";
        return $ret;
    }
    function compare_local_DH_to_zenodo()
    {   /* (Dec 22, 2026) Is our local TraitBank Reference Hierarchy file the latest version on Zenodo (concept 22776209)?
           Our file: the one match_taxa_2DH reads (DHConnLib_TB::DH_FILE: from_Zenodo/TraitBank_Reference_Hierarchy/tbHierarchyV092.tsv),
           or $this->param['file'] (absolute, or under CONTENT_RESOURCE_LOCAL_PATH), e.g. a copy downloaded by hand.
           Nothing is downloaded and nothing is changed: Zenodo's API lists each file of its latest version with its size and MD5 (asked fresh,
           no cache), and ours are computed here (md5_file: a few seconds for the 1.2 GB file).
           Same = same size and MD5 as Zenodo's file of the same name. If the latest version has no file of that name (e.g. a new
           tbHierarchyV093.tsv), ours is compared with each of its files, and the result says so.
           (Dec 24, 2026) A gzipped file on Zenodo (the new convention, e.g. hierarchy.tsv.gz) can't be compared by its MD5: when no plain file
           is ours, each .gz is streamed and unzipped in memory, never saved (zenodo_gz_content_md5(); about 150 MB for the hierarchy), and
           the size and MD5 of what it unzips to are compared with ours. Then 'zenodo_unzipped' = true.
           Returns array('same', 'zenodo_record', 'zenodo_file', 'zenodo_size', 'zenodo_md5', 'local_file', 'local_size', 'local_md5',
           'zenodo_title', 'zenodo_published', 'zenodo_files' (name => size, md5), 'local_modified', 'zenodo_unzipped',
           'zenodo_unzipped_files' (a .gz's name => size, md5 of what it unzips to)), or false.
           Also a button on the Terms Maintenance page (applications/terms_maintenance/main.php): [Compare local DH to Zenodo]. */
        require_library('connectors/DHConnLib_TB');
        $concept_id = 22776209;
        $file = trim((string) @$this->param['file']);
        if ($file === '') $file = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . '/' . DHConnLib_TB::DH_FILE;
        elseif ($file[0] !== '/') $file = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . '/' . $file;
        echo "\nTraitBank Reference Hierarchy (concept $concept_id): our local file vs Zenodo's latest version. Nothing is saved or changed.\n";
        if (!is_file($file)) { echo "ERROR: Our local file [$file] doesn't exist\n"; return false; }
        if (!($latest = $this->get_zenodo_info_using_conceptID($concept_id, 0))) { echo "ERROR: Cannot get the latest version from Zenodo\n"; return false; }
        $zfiles = array(); // name => array(size, md5)
        foreach ($latest['files'] as $f) $zfiles[$f['key']] = array('size' => (int) $f['size'], 'md5' => preg_replace('/^md5:/', '', strtolower((string) $f['checksum'])));
        echo "Zenodo's latest: record {$latest['id']}, \"{$latest['title']}\"" . ($latest['publication_date'] ? " (published {$latest['publication_date']})" : '')
            . ", https://doi.org/10.5281/zenodo.{$latest['id']}\n";
        foreach ($zfiles as $k => $z) echo "  [$k] " . number_format($z['size']) . " bytes, md5 {$z['md5']}\n";
        $name = basename($file); $size = filesize($file);
        echo "Our local file: [$file], modified " . date('Y-m-d H:i', filemtime($file)) . "\n  computing its md5...";
        $md5 = md5_file($file);
        echo "\n  [$name] " . number_format($size) . " bytes, md5 $md5\n";
        $ret = array('same' => false, 'zenodo_record' => (string) $latest['id'], 'zenodo_file' => '', 'zenodo_size' => null, 'zenodo_md5' => '',
                     'local_file' => $file, 'local_size' => $size, 'local_md5' => $md5,
                     'zenodo_title' => (string) $latest['title'], 'zenodo_published' => (string) $latest['publication_date'], 'zenodo_files' => $zfiles,
                     'local_modified' => date('Y-m-d H:i', filemtime($file)), 'zenodo_unzipped' => false, 'zenodo_unzipped_files' => array());
        if (isset($zfiles[$name])) {
            $z = $zfiles[$name];
            $ret['zenodo_file'] = $name; $ret['zenodo_size'] = $z['size']; $ret['zenodo_md5'] = $z['md5'];
            $ret['same'] = ($size === $z['size'] && $md5 === $z['md5']);
            if ($ret['same']) echo "Result: SAME. Our [$name] is the file of Zenodo's latest version (same size, same md5).\n";
            else {
                $why = array();
                if ($size !== $z['size']) $why[] = "the size differs by " . number_format(abs($size - $z['size'])) . " bytes (Zenodo's is " . ($z['size'] > $size ? 'bigger' : 'smaller') . ")";
                if ($md5 !== $z['md5']) $why[] = "the md5 differs";
                echo "Result: DIFFERENT. Our [$name] is not the file of Zenodo's latest version: " . implode(', and ', $why) . ".\n";
            }
        }
        else {
            foreach ($zfiles as $k => $z) if ($size === $z['size'] && $md5 === $z['md5']) {
                $ret['same'] = true; $ret['zenodo_file'] = $k; $ret['zenodo_size'] = $z['size']; $ret['zenodo_md5'] = $z['md5'];
                echo "Result: SAME content. Zenodo's latest version has no [$name], but its [$k] is the same file (same size, same md5).\n";
                break;
            }
            // (Dec 24, 2026) a .gz (e.g. hierarchy.tsv.gz): what it unzips to, streamed (never saved)
            $streamed = false;
            if (!$ret['same']) foreach ($latest['files'] as $f) {
                if (!preg_match('/\.gz$/i', (string) $f['key'])) continue;
                echo "  [{$f['key']}] is gzipped: streaming and unzipping it in memory (not saved) to compare what it unzips to...\n";
                $streamed = true;
                if (!($u = $this->zenodo_gz_content_md5($f['url'], $zfiles[$f['key']]['md5']))) { echo "  ERROR: [{$f['key']}] could not be read; not compared\n"; continue; }
                echo "  [{$f['key']}] unzips to " . number_format($u['size']) . " bytes, md5 {$u['md5']}\n";
                $ret['zenodo_unzipped_files'][$f['key']] = array('size' => $u['size'], 'md5' => $u['md5']); // for the page's table
                if ($u['size'] === $size && $u['md5'] === $md5) {
                    $ret['same'] = true; $ret['zenodo_unzipped'] = true; $ret['zenodo_file'] = $f['key']; $ret['zenodo_size'] = $u['size']; $ret['zenodo_md5'] = $u['md5'];
                    echo "Result: SAME content. Zenodo's [{$f['key']}] unzips to exactly our [$name] (same size, same md5).\n";
                    break;
                }
            }
            if (!$ret['same']) echo "Result: DIFFERENT. Zenodo's latest version has no [$name], and none of its files is ours (size and md5"
                . ($streamed ? "; a gzipped one by what it unzips to" : '') . "). It may be a newer version of the hierarchy: see the file names above.\n";
            if ($streamed) { echo "Nothing was saved or changed.\n"; return $ret; }
        }
        echo "Nothing was downloaded or changed.\n";
        return $ret;
    }
    function zenodo_gz_content_md5($url, $gz_md5 = '')
    {   /* (Dec 24, 2026) a gzipped file on Zenodo (e.g. hierarchy.tsv.gz), downloaded as a stream and unzipped in memory, chunk by chunk:
           nothing is saved, and a big file never fills the memory. $gz_md5: Zenodo's MD5 of the .gz, checked when given.
           Returns array('size' => bytes it unzips to, 'md5' => MD5 of what it unzips to, 'gz_bytes', 'gz_md5'), or false (printed why).
           Tried up to 3 times (Zenodo sometimes answers 503 for a while). Also for file:// URLs (tests). */
        for ($try = 1; $try <= 3; $try++) {
            $inf = inflate_init(ZLIB_ENCODING_GZIP);
            $h = hash_init('md5'); $hz = hash_init('md5'); $st = array('size' => 0, 'gz' => 0, 'err' => '', 'end' => false);
            $ch = curl_init($url);
            curl_setopt_array($ch, array(CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'EOL-Zenodo-connector/1.0', CURLOPT_CONNECTTIMEOUT => 60,
                CURLOPT_TIMEOUT => 3600, CURLOPT_FAILONERROR => true,
                CURLOPT_WRITEFUNCTION => function ($ch, $data) use ($inf, $h, $hz, &$st) {
                    hash_update($hz, $data); $st['gz'] += strlen($data);
                    $out = @inflate_add($inf, $data, ZLIB_SYNC_FLUSH);
                    if ($out === false) { $st['err'] = "it is not a sound gzip file"; return 0; } // 0: curl stops
                    hash_update($h, $out); $st['size'] += strlen($out);
                    $st['end'] = (inflate_get_status($inf) === ZLIB_STREAM_END); // the gzip stream's end was read
                    return strlen($data);
                }));
            $ok = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $cerr = curl_error($ch);
            if ($ok && $st['err'] === '') {
                if (!$st['end']) { // its end not read yet (a FINISH after the end would be a "buffer error": only when needed)
                    $out = @inflate_add($inf, '', ZLIB_FINISH);
                    if ($out === false || inflate_get_status($inf) !== ZLIB_STREAM_END) $st['err'] = "it ends too early (not a complete gzip file)";
                    else { hash_update($h, $out); $st['size'] += strlen($out); }
                }
                $gz = hash_final($hz);
                if ($st['err'] === '' && $gz_md5 !== '' && $gz !== strtolower($gz_md5)) $st['err'] = "its MD5 ($gz) isn't Zenodo's ($gz_md5)";
                if ($st['err'] === '') return array('size' => $st['size'], 'md5' => hash_final($h), 'gz_bytes' => $st['gz'], 'gz_md5' => $gz);
                echo "  ERROR: [$url]: " . $st['err'] . "\n"; return false;
            }
            if ($st['err'] !== '') { echo "  ERROR: [$url]: " . $st['err'] . "\n"; return false; }
            echo "  Cannot download [$url] (HTTP $code" . ($cerr !== '' ? ", $cerr" : '') . ")" . ($try < 3 ? ", trying again in 20 s" : '') . "\n";
            if ($try < 3) sleep(20);
        }
        return false;
    }
    function check_processed_TraitBank_datasets()
    {   /* Report only, changes nothing: what each Data Managers' dataset needs, in the loop of the Data Managers' plan (Dec 21, 2026): they publish
           a version -> we process it (its Jenkins job in "03 Generate TB Files") -> we upload the result as a new version of the same dataset
           (process_legacy_dwca.php upload_DMTraits_2Zenodo, signed "TraitBank Maintenance ..., record N") -> someone publishes a newer one -> ...
           For the Data Managers' datasets of the Zenodo 'traitbank' community: not Terms, References and DH (they aren't processed),
           and (Dec 14, 2026) not the "TraitBank from DwCA" records (group 'from_dwca': processed from the legacy DwCAs, see traitbank_group()).
           Status per dataset (Dec 21, 2026; were up to date / re-process / download first / not processed yet):
             'up to date'        Zenodo's latest version is our processed version (version_is_ours()): nothing to do
             'upload'            our processed files were made from Zenodo's latest version (TB_files/<concept_id>.processed_record_id), not uploaded yet
             'process'           Zenodo's latest version isn't ours and isn't processed yet: run the dataset's Jenkins job (it downloads it)
             'not processed yet' no _TraitBank/input_files/
           Returns array(status => [labels], 'details' => array(label => array(...))), or false. */
        $main = array_keys(self::SPECIAL_DATASETS); // Terms, References (Sources), DH
        if (!($csv = $this->generate_Zenodo_TraitBank_datasets_inCSV())) { echo "ERROR: Cannot get the TraitBank datasets list from Zenodo\n"; return false; }
        $datasets = array();
        $fh = fopen($csv, "r");
        $fields = fgetcsv($fh, 0, ',', '"', '');
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $rec = array_combine($fields, array_pad($row, count($fields), ''));
            if (in_array((int) $rec['concept_id'], $main)) continue;
            if (($rec['group'] ?? '') === 'from_dwca') continue; // (Dec 14, 2026)
            $datasets[$rec['concept_id']] = array('record_id' => (string) $rec['record_id'], 'title' => $rec['title'], 'description' => (string) ($rec['description'] ?? ''));
        }
        fclose($fh);
        echo "\nTraitBank datasets to check: " . count($datasets) . " (report only, nothing is changed)\n";
        $newest = function ($dir) { // newest file time in $dir, or 0 if no files
            $t = 0;
            if (is_dir($dir)) foreach (scandir($dir) as $f) if ($f[0] !== '.' && is_file("$dir/$f")) $t = max($t, filemtime("$dir/$f"));
            return $t;
        };
        $dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/";
        $ret = array('up to date' => array(), 'upload' => array(), 'process' => array(), 'not processed yet' => array(), 'details' => array());
        foreach ($datasets as $concept_id => $d) {
            $label   = "$concept_id {$d['title']}";
            $folder  = $this->get_dataset_folder_name($concept_id, $d['title']);
            $latest  = $d['record_id'];
            $raw     = is_file($dir . "$concept_id.record_id") ? trim(file_get_contents($dir . "$concept_id.record_id")) : '';
            $stamp   = is_file($dir . "$concept_id.processed_record_id") ? trim(file_get_contents($dir . "$concept_id.processed_record_id")) : '';
            $t_raw   = $newest($dir . "$folder/input_files");
            $t_proc  = $newest($dir . "{$folder}_TraitBank/input_files");
            $signed  = self::last_auto_upload_line($d['description']); // who signed the latest version last, if anyone
            $x = array('latest' => $latest, 'raw_record' => $raw, 'stamp' => $stamp, 'folder' => "{$folder}_TraitBank", 'upload_cmd' => '',
                       'raw_date' => $t_raw ? date('Y-m-d H:i', $t_raw) : '', 'processed_date' => $t_proc ? date('Y-m-d H:i', $t_proc) : '', 'why' => '');
            if (self::version_is_ours($d['description'], $latest)) {
                $status = 'up to date';
                $x['why'] = "the latest version, record $latest, is our processed version" . ($raw !== $latest ? " (our local copy is " . ($raw !== '' ? "record $raw" : "missing") . ": refresh it)" : '');
            }
            elseif (!$t_proc) { $status = 'not processed yet'; $x['why'] = "no {$folder}_TraitBank/input_files/; the latest version is record $latest"; }
            elseif ($stamp !== '' && $stamp === $latest) {
                $status = 'upload';
                $x['why'] = "processed from the latest version, record $latest; not uploaded yet";
                $x['upload_cmd'] = "php process_legacy_dwca.php _ '{\"task\": \"upload_DMTraits_2Zenodo\", \"name\": \"" . str_replace(array('"', "'"), '', $d['title'])
                                 . "\", \"folder\": \"{$folder}_TraitBank\", \"source_record\": $latest}'";
            }
            else {
                $status = 'process';
                $x['why'] = "the latest version, record $latest, " . ($signed ? "was last signed by " . $signed['tool'] . " " . $signed['date'] . ($signed['record'] !== '' ? " (record {$signed['record']})" : '') : "isn't ours")
                          . "; our processed files are from " . ($stamp !== '' ? "record $stamp" : "an unknown version");
            }
            echo str_pad(ucfirst($status) . ':', 20) . "[$label] ({$x['why']})\n";
            $ret[$status][] = $label;
            $ret['details'][$label] = $x + array('status' => $status, 'concept_id' => (string) $concept_id, 'title' => $d['title']);
        }
        echo "\n=== Summary ===\n";
        foreach ($ret as $status => $labels) if ($status != 'details') echo str_pad($status . ':', 20) . count($labels) . ($labels && $status != 'up to date' ? "\n    " . implode("\n    ", $labels) : '') . "\n";
        if ($ret['process'] || $ret['not processed yet']) echo "Process: run the dataset's Jenkins job in \"03 Generate TB Files\" (it downloads Zenodo's latest version first).\n";
        if ($ret['upload']) {
            echo "Upload (a draft first; then the same command + \"publish\": 1), in update_resources/connectors:\n";
            foreach ($ret['upload'] as $label) echo "    " . $ret['details'][$label]['upload_cmd'] . "\n";
        }
        return $ret;
    }
    function abbreviate_title($str)
    {   // e.g. "Biochemistry and Natural Products" -> "Biochemistry_and_Natu_Prod" (1st word complete, first 4 chars of every other word, joined by "_")
        //      "Fungal ecology, trait records and taxonomic metadata" -> "Fungal_ecol_trai_reco_and_taxo_meta"
        // accents removed, letter kept: "Écologie Végétale" -> "Ecologie_Vege"
        if (class_exists('Transliterator')) $str = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC')->transliterate($str);
        else                                $str = iconv('UTF-8', 'ASCII//TRANSLIT', $str); // PHP intl extension not installed (e.g. our Docker container)
        // characters that break folder paths act as word separators, so they become "_": "Plants/Fungi" -> "Plants_Fung"
        $str = preg_replace('#[/\\\\:*?"<>|\x00-\x1F]#u', ' ', $str);
        $str = preg_replace('/^\.+/', '', trim($str)); // no leading dots: avoids hidden folders and "." / ".."
        $words = preg_split('/\s+/u', trim($str), -1, PREG_SPLIT_NO_EMPTY);
        if (!$words) return '';
        $first = rtrim(array_shift($words), ',;.'); // 1st word complete, minus trailing punctuation e.g. "Fungi," -> "Fungi"
        return implode('_', array_merge(array($first), array_map(fn($w) => mb_substr($w, 0, 4), $words)));
    }
    function get_dataset_folder_name($concept_id, $title)
    {   // e.g. (23067562, "Biochemistry and Natural Products") -> "23067562_Bioc_and_Natu_Prod"
        // The name comes from Zenodo's title, but a folder we already have is kept when the title changes (Nov 29, 2026):
        // e.g. References (22776838) was renamed "Sources" on Zenodo on Nov 27, 2026: until our folder was renamed to 22776838_Sources/ (Nov 29, 2026), 22776838_References/ was kept.
        // Otherwise the tools would look in a new, empty folder, and a download would put a second master there.
        //   1. the title's folder exists -> it
        //   2. else exactly one raw folder [concept_id]_* exists (not a processed *_TraitBank one) -> that one
        //   3. else (nothing downloaded yet, or several old folders) -> the title's name
        $abbrev = $this->abbreviate_title((string) $title);
        $name   = $concept_id . ($abbrev !== '' ? "_$abbrev" : '');
        $dir    = $this->zenodo_local_dir();
        if (is_dir($dir . $name)) return $name;
        $found = array();
        foreach (glob($dir . $concept_id . '_*', GLOB_ONLYDIR) ?: array() as $path) {
            $base = basename($path);
            if (substr($base, -10) !== '_TraitBank') $found[] = $base;
        }
        if (count($found) !== 1) return $name;
        static $told = array(); // say it once per run
        if (!isset($told[$concept_id])) {
            $told[$concept_id] = true;
            echo "NOTE: Zenodo's title of [$concept_id] is now \"$title\": using our existing folder [{$found[0]}]\n";
        }
        return $found[0];
    }
    function get_dataset_debug_folder($concept_id, $createYN = true)
    {   // e.g. 23072941 -> [CONTENT_RESOURCE_LOCAL_PATH]/TB_files/23072941_Locomotion_TraitBank/debug
        // (Dec 8, 2026) each dataset's own folder for debug reports:
        //   {concept_id}_checkErrors_debug_YYYY-MM-DD.txt     (generate_TB_files; was the TB_files/ root)
        //   {concept_id}_UndefinedRefIDs_debug_YYYY-MM-DD.txt (convert_new_model_2DwCA; was the resources folder root), and its x_ copies after References Maintenance reads it
        // it is in the processed *_TraitBank folder, next to analyze_MoF's neo4j_analyzed/ (the raw folder holds Zenodo's files only).
        // generate_TB_files empties *_TraitBank on each run but keeps debug/ (empty_folder_keep_analyzed()), and its zip leaves debug/ out (zip_TB_folder()).
        // Briefly (Dec 8, 2026) it was the raw folder's debug/: move_old_debug_files() moves those reports here.
        // returns false if the dataset folder can't be resolved, or debug/ can't be created
        if (!$concept_id || !($arr = $this->get_zenodo_info_using_conceptID($concept_id))) return false;
        $dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/" . $this->get_dataset_folder_name($concept_id, $arr['title']) . "_TraitBank/debug";
        if ($createYN && !is_dir($dir)) { @mkdir($dir, 0777, true); @chmod($dir, 0777); } // writable by both the web and the Jenkins containers, same as history_dir()
        return ($createYN && !is_dir($dir)) ? false : $dir;
    }
    function move_old_debug_files($concept_id, $kind)
    {   // (Dec 8, 2026) moves a dataset's debug reports from their old location into its debug/ folder (get_dataset_debug_folder())
        // $kind 'checkErrors':     TB_files/{concept_id}_checkErrors_debug_*.txt
        //       e.g. TB_files/23072941_checkErrors_debug_2026-11-03.txt -> TB_files/23072941_Locomotion_TraitBank/debug/
        // $kind 'UndefinedRefIDs': [resources]/{concept_id}_UndefinedRefIDs_debug_*.txt and x_{concept_id}_UndefinedRefIDs_debug_*.txt
        //       e.g. 23072529_UndefinedRefIDs_debug_2026-12-06.txt -> TB_files/23072529_Algae_TraitBank/debug/
        // both kinds: also from the raw folder's debug/ (their home for a few hours on Dec 8, 2026), e.g. TB_files/23072529_Algae/debug/;
        //       that folder is removed once empty
        // a file already in debug/ with the same name is not overwritten: the old one is left in place. Safe to call on every run.
        // returns the number of files moved
        $roots = array('checkErrors' => rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files", 'UndefinedRefIDs' => rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/'));
        if (!($root = @$roots[$kind])) { echo "\nmove_old_debug_files(): unknown kind [$kind]\n"; return 0; }
        $old_dirs = array($root);
        foreach (glob(rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/{$concept_id}_*/debug", GLOB_ONLYDIR) ?: array() as $d) {
            if (substr(basename(dirname($d)), -10) !== '_TraitBank') $old_dirs[] = $d; // raw folder's debug/
        }
        $old = array();
        foreach ($old_dirs as $d) {
            $old = array_merge($old, glob("$d/{$concept_id}_{$kind}_debug_*.txt") ?: array());
            if ($kind == 'UndefinedRefIDs') $old = array_merge($old, glob("$d/x_{$concept_id}_{$kind}_debug_*.txt") ?: array()); // already read by References Maintenance
        }
        if (!$old) return 0;
        if (!($debug_dir = $this->get_dataset_debug_folder($concept_id))) { echo "\nCannot resolve the debug/ folder of [$concept_id], old $kind files not moved\n"; return 0; }
        $moved = 0;
        foreach ($old as $file) {
            $dest = "$debug_dir/" . basename($file);
            if (file_exists($dest)) { echo "\nAlready in debug/, not moved: [" . basename($file) . "]\n"; continue; }
            if (rename($file, $dest)) { $moved++; echo "\nMoved: [" . basename($file) . "] -> [" . basename(dirname($debug_dir)) . "/debug/]\n"; }
            else echo "\nERROR: cannot move [$file] to [$dest]\n";
        }
        foreach (array_slice($old_dirs, 1) as $d) @rmdir($d); // the raw folder's debug/, only if now empty (it may still hold the other kind)
        return $moved;
    }
    function get_generic_file_path($concept_id, $basename, $processedYN = false)
    {   // e.g. (23067562, 'traits') -> [CONTENT_RESOURCE_LOCAL_PATH]/TB_files/23067562_Bioc_and_Natu_Prod/input_files/traits.tsv
        // $basename: file name without extension, e.g. 'traits', 'taxon', 'occurrences' -- finds [basename].tsv or [basename].txt
        //            (extension varies per dataset: taxon.tsv vs taxon.txt); if both exist, .tsv is used
        //            a name with extension, e.g. 'occurrences.txt', is also accepted and matched exactly
        //            if neither exists, a versioned name is also a valid hit, e.g. 'terms' -> terms_0.9.tsv (highest version wins)
        //            and so is a numbered copy, e.g. 'taxon' -> 'taxon (2).tsv' (name given by a browser when the file was downloaded twice)
        //            'occurrence' and 'occurrences' are interchangeable: either one finds occurrence.tsv|.txt or occurrences.tsv|.txt
        //            (Dec 21, 2026) case is ignored: 'traits' also finds Traits.tsv (our processed files, when a dataset's latest version on Zenodo
        //            is one we uploaded); the exact case wins if both exist. See find_file_ci().
        //            (Dec 24, 2026) singular and plural are interchangeable, as 'occurrence(s)': 'trait'/'traits', 'source'/'sources', 'term'/'terms'
        //            (the new names: trait.tsv, ...; see NAME_ALIASES). The given name is tried first.
        // folder name uses the current title (cached lookup), the same way do_zenodo_stuff() names it when extracting
        if (!($arr = $this->get_zenodo_info_using_conceptID($concept_id))) return false;
        $folder_name = $this->get_dataset_folder_name($concept_id, $arr['title']);  //e.g. '23067562_Bioc_and_Natu_Prod'               -> raw files from Zenodo
        if($processedYN) $folder_name .= '_TraitBank';                          //e.g. '23067562_Bioc_and_Natu_Prod_TraitBank' -> prod of name-matching already
        $dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/$folder_name/input_files/";
        if (($exact = self::find_file_ci($dir, $basename)) !== null) return $dir . $exact; // exact name given, e.g. 'occurrences.txt'
        $names = self::name_aliases($basename); // e.g. 'Traits' -> ['Traits', 'trait']; 'occurrence' -> ['occurrence', 'occurrences']
        $candidates = array();
        foreach ($names as $name) { $candidates[] = "$name.tsv"; $candidates[] = "$name.txt"; } // the given name first, .tsv first = preferred
        $found = array();
        foreach ($candidates as $c) if (($f = self::find_file_ci($dir, $c)) !== null && !in_array($f, $found, true)) $found[] = $f; // real names, e.g. Traits.tsv
        if ($found && strcasecmp(basename($found[0], '.' . pathinfo($found[0], PATHINFO_EXTENSION)), $basename) !== 0) echo "Using [$found[0]] for [$basename]\n";
        if (!$found && ($versioned = self::find_versioned_file($dir, $names))) {
            if (!preg_match('/ \(\d+\)\.(tsv|txt)$/', $versioned)) echo "Using versioned file [$versioned] for [$basename]\n"; // shown for e.g. terms_0.9.tsv; not for numbered copies e.g. 'taxon (2).tsv'
            return $dir . $versioned;
        }
        if (!$found) {
            echo "[" . implode("] or [", $candidates) . "] (or e.g. [{$basename}_0.9.tsv] or [$basename (2).tsv]) not found in [$folder_name/input_files/], run do_zenodo_stuff($concept_id) first\n";
            return false;
        }
        if (count($found) > 1) echo "Several of [" . implode("], [", $found) . "] exist in [$folder_name/input_files/], using [$found[0]]\n";
        if (!$processedYN && in_array($found[0], self::PROTECTED_INPUT_FILES[(string) $concept_id] ?? array())) {
            $this->check_unmerged_zenodo_copies($concept_id, $found[0], $dir . $found[0]); // suggests a merge if Zenodo's copy has changes we don't
        }
        return $dir . $found[0];
    }
    private function find_versioned_file($dir, $basenames)
    {   // e.g. ($dir, array('terms')) -> 'terms_0.9.tsv'; ($dir, array('taxon')) -> 'taxon (2).tsv'
        // matches [basename]_[version].tsv|.txt where version is like 1, 0.9, 1.2.3
        //     and [basename] ([n]).tsv|.txt -- a numbered copy, e.g. a browser's name for a file downloaded twice
        // $basenames: the name and its aliases, e.g. array('occurrence', 'occurrences')
        // if several match: versioned names before numbered copies, then the highest version/number, then .tsv before .txt
        // (Dec 21, 2026) case is ignored, e.g. 'Traits (2).tsv'
        $names = implode('|', array_map(fn($b) => preg_quote($b, '/'), (array) $basenames));
        $hits = array();
        foreach (@scandir($dir) ?: array() as $f) { // @: folder may not exist yet
            if (!preg_match('/^(?:' . $names . ')(?:_(\d+(?:\.\d+)*)| \((\d+)\))\.(tsv|txt)$/i', $f, $m)) continue;
            $copyYN = ($m[1] === '');
            $hits[] = array('file' => $f, 'kind' => $copyYN ? 1 : 0, 'version' => $copyYN ? $m[2] : $m[1], 'ext' => $m[3]);
        }
        if (!$hits) return false;
        usort($hits, fn($a, $b) => ($a['kind'] <=> $b['kind']) ?: version_compare($b['version'], $a['version']) ?: strcmp($a['ext'], $b['ext']));
        if (count($hits) > 1) echo "Several versions/copies of [" . implode('|', (array) $basenames) . "] in [$dir]: " . implode(', ', array_column($hits, 'file')) . "\n";
        return $hits[0]['file'];
    }
    function get_records_from_input_file($folder_name, $filename = null)
    {   // e.g. ('22776578_Term', 'terms_0.9.tsv') -> $output[0] = array('attribution' => ..., 'definition' => ..., 'name' => ..., ...)
        // $filename: optional, if null and input_files/ has exactly one .tsv file, that file is used
        $dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/$folder_name/input_files/";
        if (!is_dir($dir)) {
            echo "Folder not found [$folder_name/input_files/]\n";
            return false;
        }
        if ($filename === null) {
            $tsv_files = array_map('basename', glob($dir . "*.tsv"));
            if (count($tsv_files) !== 1) {
                echo "Please specify a filename, found " . count($tsv_files) . " .tsv files in [$folder_name/input_files/]: " . implode(", ", $tsv_files) . "\n";
                return false;
            }
            $filename = $tsv_files[0];
        }
        if (!($fh = @fopen($dir . $filename, "r"))) {
            echo "Cannot open [$folder_name/input_files/$filename]\n";
            return false;
        }

        $output = array(); $headers = null; $line_no = 0; $mismatch_reported = false;
        while (($line = fgets($fh)) !== false) {
            $line_no++;
            $line = rtrim($line, "\r\n"); // files may have Windows (CRLF) line endings
            if ($line === '') continue;
            if ($headers === null) { // first line: headers
                $line    = preg_replace('/^\xEF\xBB\xBF/', '', $line); // strip UTF-8 BOM
                $headers = array_map('trim', explode("\t", $line));
                continue;
            }
            $values = explode("\t", $line);
            if (count($values) !== count($headers)) {
                if (!$mismatch_reported) {
                    echo "Warning: line $line_no of [$filename] has " . count($values) . " fields, expected " . count($headers) . " (padded/truncated; further mismatches not reported)\n";
                    $mismatch_reported = true;
                }
                $values = array_slice(array_pad($values, count($headers), ''), 0, count($headers));
            }
            $output[] = array_combine($headers, $values);
        }
        fclose($fh);
        return $output;
    }
    function get_headers($concept_id, $basename, $processedYN = false, $shortNamesYN = true)
    {   // e.g. (22943003, 'taxon')  -> headers of TB_files/22943003_Palm/input_files/taxon.txt
        //      (22943003, 'traits') -> headers of TB_files/22943003_Palm/input_files/traits.tsv
        // $processedYN: true reads from the [folder]_TraitBank/input_files/ folder instead, same as get_generic_file_path()
        // $shortNamesYN: true returns short names via small_field(), e.g. 'http://rs.tdwg.org/dwc/terms/TaxonID' -> 'taxonID'
        if (!($file = $this->get_generic_file_path($concept_id, $basename, $processedYN))) return false;
        if (!($fh = @fopen($file, "r"))) {
            echo "Cannot open [$file]\n";
            return false;
        }
        $headers = false;
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') continue;
            $line    = preg_replace('/^\xEF\xBB\xBF/', '', $line); // strip UTF-8 BOM
            $headers = array_map('trim', explode("\t", $line));
            break;
        }
        fclose($fh);
        if ($headers && $shortNamesYN) $headers = array_map(fn($h) => $this->small_field($h), $headers);
        if ($headers) $headers = array_map(fn($h) => $h === 'tb:taxonKey' ? 'taxonKey' : $h, $headers); // also when $shortNamesYN is false
        return $headers;
    }
    function insert_array($arr, $value, $after)
    {   // e.g. (array('a', 'b', 'd'), 'c', 'b') -> array('a', 'b', 'c', 'd')
        // $value: what to add; $after: the existing value to add it after (first match)
        // if $after is not in $arr, $value is appended at the end
        $pos = array_search($after, $arr, true);
        if ($pos === false) {
            echo "[$after] not found, [$value] appended at the end\n";
            $arr[] = $value;
            return $arr;
        }
        $index = array_search($pos, array_keys($arr), true); // position in the list, works for any keys
        array_splice($arr, $index + 1, 0, array($value));
        return $arr;
    }
    function list_files_row_counts($concept_id)
    {   // e.g. 23067562 -> lists files and row counts (excluding header line) in:
        //   TB_files/23067562_Bioc_and_Natu_Prod/input_files/
        //   TB_files/23067562_Bioc_and_Natu_Prod_TraitBank/input_files/   (only folders that exist)
        // returns array('23067562_Bioc_and_Natu_Prod' => array('taxon.tsv' => 512, ...), ...) or false
        if (!($title = $this->get_zenodo_title_using_conceptID($concept_id))) return false;
        $base   = $concept_id . "_" . $this->abbreviate_title($title);
        $tb_dir = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/";
        $output = array();
        foreach (array($base, "{$base}_TraitBank") as $folder_name) {
            $dir = $tb_dir . "$folder_name/input_files/";
            if (!is_dir($dir)) {
                echo "Folder not found, skipped [$folder_name/input_files/]\n";
                continue;
            }
            echo "\n[$folder_name/input_files/]\n";
            foreach (glob($dir . "*") as $file) { // glob skips hidden files e.g. .DS_Store
                if (!is_file($file)) continue;
                if (!($fh = @fopen($file, "r"))) {
                    echo "Cannot open [$folder_name/input_files/" . basename($file) . "]\n";
                    continue;
                }
                $rows = 0;
                while (($line = fgets($fh)) !== false) {
                    if (rtrim($line, "\r\n") !== '') $rows++; // blank lines not counted, same as get_records_from_input_file()
                }
                fclose($fh);
                $rows = max(0, $rows - 1); // exclude header line
                $output[$folder_name][basename($file)] = $rows;
                echo "  " . str_pad(basename($file), 30) . number_format($rows) . "\n";
            }
        }
        return $output;
    }
    public static function empty_folder_keep_analyzed($dir)
    {   // (Dec 7, 2026) empties a dataset folder (TB_files/X_TraitBank, TB_files_from_DwCA/X_TraitBank) but keeps its neo4j_analyzed/ (analyze_MoF's reports)
        // (Dec 8, 2026) and its debug/ (checkErrors and UndefinedRefIDs reports, see get_dataset_debug_folder())
        $dir = rtrim((string) $dir, '/');
        if($dir === '' || !is_dir($dir)) return;
        foreach(glob("$dir/{,.}*", GLOB_BRACE) as $path) {
            $b = basename($path);
            if($b == '.' || $b == '..' || $b == 'neo4j_analyzed' || $b == 'debug') continue;
            if(is_dir($path)) recursive_rmdir($path);
            else unlink($path);
        }
    }
    function small_field($uri)
    {
        // (Dec 5, 2026) only a whole column name TaxonID (or a URI ending in /TaxonID, #TaxonID, :TaxonID): was any "TaxonID", which made targetTaxonID 'targettaxonID'
        $uri = preg_replace('~(^|[/#:])TaxonID(\s*)$~', '$1taxonID$2', (string) $uri); // (\s*): the last column may end in \r or \n
        $uri = str_replace("tb:taxonKey", "taxonKey", $uri);
        $uri = str_replace("tb:tbKey", "taxonKey", $uri);
        $uri = str_replace("tb:taxonMap", "taxonMap", $uri);
        // URI with a #fragment: the name is after the '#', e.g. 'http://ncicb.nci.nih.gov/xml/owl/EVS/Thesaurus.owl#Standard_Deviation' -> 'Standard_Deviation' (not 'Thesaurus')
        if (($pos = strrpos($uri, '#')) !== false && $pos < strlen($uri) - 1) return trim(substr($uri, $pos + 1));
        return trim(pathinfo($uri, PATHINFO_FILENAME));
    }
    function build_eol_terms_from_Zenodo_dataset()
    {
        if(!($tsv_file = $this->get_generic_file_path($this->main_datasets['Terms'], 'terms', false))) exit("\nERROR: Cannot access terms file\n");
        $ret = self::process_tsv_file($tsv_file, 'build_eol_terms');
        return $ret;        
    }
    function process_tsv_file($tsv_file, $task)
    {
        $unique = array(); $final = array();
        echo "\nprocess_table: [$task] [$tsv_file]...\n"; $i = 0;
        foreach(new FileIterator($tsv_file) as $line => $row) { $i++;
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
            /*Array(
                [attribution] => 
                [definition] => can be directly disassembled into into multiple similar parts, including this
                [name] => has component
                [type] => measurement
                [uri] => http://purl.obolibrary.org/obo/RO_0002180
                [parent uris] => 
                [synonym of uri] => 
                [units term] => 
                [symmetrical assoc] => 
                [inverse of] => 
                [incompatible with clade] => 
                [exclusive to clade] => 
            )            
            */
            if($task == 'build_eol_terms') {
                $rec['parent_uris'] = array();
                $rec['synonym_of_uri'] = array();
                if($val = $rec['parent uris'])      $rec['parent_uris']    = self::format_pipe_delimited_string($val);
                if($val = $rec['synonym of uri'])   $rec['synonym_of_uri'] = self::format_pipe_delimited_string($val);
                unset($rec['parent uris']);
                unset($rec['synonym of uri']);

                $md5 = md5($rec['name'].$rec['type'].$rec['uri']);
                if(!isset($unique[$md5])) {
                    $final['terms'][] = $rec;
                    $unique[$md5] = '';
                    // if($rec['uri'] == 'http://eol.org/schema/terms/TrophicGuild') {print_r($rec); exit("\nelix 2\n");}
                }
            }
        }
        return $final;
    }
    private function format_pipe_delimited_string($str)
    {
        $arr = explode("|", $str);
        $arr = array_map('trim', $arr);
        return $arr;
    }
}
?>