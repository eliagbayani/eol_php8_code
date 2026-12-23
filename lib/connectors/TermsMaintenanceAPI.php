<?php
namespace php_active_record;
/* Maintenance of the TraitBank Terms file (Zenodo concept 22776577), called by update_resources/connectors/do_terms_mtce.php
   The master of the Terms is a Google Sheet, edited by the data managers:
       https://docs.google.com/spreadsheets/d/1D5L2ySCI23sWR_LBGc7ClOl7J5_oUtnBY7bW-9wObC4
   Task update_terms_from_googlesheet: download the sheet -> build terms.tsv -> quality control (QC)
       -> QC fails:   Terms_file_errors_YYYY-MM-DD-HH-MM.tsv (to be emailed to the data manager), nothing is uploaded
       -> QC passes:  terms.tsv is uploaded to Zenodo as term.tsv.gz (a draft, unless "publish": 1). (Dec 24, 2026: gzipped, the Data Managers'
                      convention; was the plain terms_1.0.tsv, which a new version no longer has. Our local copy keeps the name terms_1.0.tsv.)
   Task apply_googlesheet_to_local (Dec 19, 2026): the same download + build + QC, never uploads; QC passes -> terms.tsv becomes our local copy
       in TB_files (used by the pipelines), for Google Sheet edits the Data Managers haven't published on Zenodo yet. See apply_googlesheet_to_local().
----------------------------------------------------
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class TermsMaintenanceAPI extends GenerateTB_Files_Functions
{
    const GOOGLE_SHEET_ID  = '1D5L2ySCI23sWR_LBGc7ClOl7J5_oUtnBY7bW-9wObC4';
    const ZENODO_FILENAME  = 'term.tsv.gz';   // (Dec 24, 2026) the file name on Zenodo (gzipped; was terms_1.0.tsv); our terms.tsv replaces it
    const OLD_ZENODO_FILENAMES = array('terms_1.0.tsv'); // (Dec 24, 2026) still read, from older versions; removed from the new version we upload
    const LOCAL_FILENAME   = 'terms_1.0.tsv'; // (Dec 24, 2026) our local copy in TB_files keeps its name (ZenodoTraitBankAPI::ZIPPED_ZENODO_FILES)
    // the published columns, in the published order; the sheet's other columns (delete?, new term for dataset, notes) are working columns, not published
    const COLUMNS          = array('attribution', 'definition', 'name', 'type', 'uri', 'parent uris', 'synonym of uri', 'units term',
                                   'symmetrical assoc', 'inverse of', 'incompatible with clade', 'exclusive to clade');
    const PRIMARY_FIELDS   = array('name', 'type', 'uri');                                                  // must not be blank
    const URI_FIELDS       = array('uri', 'parent uris', 'synonym of uri', 'units term', 'inverse of');      // must be valid URIs ('parent uris': each part)
    const MULTI_URI_FIELDS = array('parent uris');                                                          // several values, separated by '|' only
    const BOOLEAN_FIELDS   = array('symmetrical assoc');                                                    // TRUE, FALSE or blank
    const TYPES            = array('association', 'measurement', 'value', 'metadata');                      // the only valid [type] values
    const KEEP_LATEST      = 5;                                                                             // keep only the newest 5 sheet downloads
    const KEEP_REPORTS     = 10;                                                                            // keep only the newest 10 error reports
    const SHEET_RE         = '/^terms_googlesheet_\d{8}_\d{6}\.tsv$/';                                     // the sheet downloads in work_dir
    const REPORT_RE        = '/^Terms_file_errors_\d{4}-\d{2}-\d{2}-\d{2}-\d{2}\.tsv$/';                   // the error reports in work_dir

    function __construct($param) {
        $this->param = $param; print_r($param);
        $this->download_options = array('resource_id' => 'neo4j_tb', 'cache' => 1, 'download_wait_time' => 1000000, 'expire_seconds' => 60*60*24*1, 'timeout' => 60*3, 'download_attempts' => 1, 'delay_in_minutes' => 1);
        $this->debug = array();
        $this->main_datasets = array('Terms_conceptID' => 22776577, 'References_conceptID' => 22776838, 'DH_conceptID' => 22776209);
        $this->work_dir = CONTENT_RESOURCE_LOCAL_PATH . "Terms_maintenance/"; // all our files: the sheet downloads, terms.tsv, the error reports
        $this->report = array(); // QC findings: array(severity, check, sheet_row, uri, name, type, field, value, message)
    }
    function start()
    {
        $task = $this->param['task'];
        if($task == 'update_terms_from_googlesheet') {
            // /* Google Sheet -> terms.tsv -> QC -> error report, or upload to Zenodo (draft, unless "publish": 1). "dry_run_YN": 1 = QC only
            $ret = self::update_terms_from_googlesheet();
            if($ret) echo "\nResult: " . json_encode($ret) . "\n";
            return $ret; // used by applications/terms_maintenance/main.php
            // */
        }
        elseif($task == 'compare_local_to_zenodo') {
            // (Dec 6, 2026) our local Terms copy (TB_files) vs Zenodo's latest: equal (same record + same md5) -> nothing; else download + overwrite ("dry_run_YN": 1 = compare only)
            $ret = self::compare_local_to_zenodo();
            if($ret) echo "\nResult: " . json_encode($ret) . "\n";
            return $ret; // used by applications/terms_maintenance/main.php [Compare local terms to Zenodo]
        }
        elseif($task == 'apply_googlesheet_to_local') {
            // (Dec 19, 2026) the Google Sheet (or "file": the checked download) -> QC -> our local Terms copy in TB_files; never uploads
            $ret = self::apply_googlesheet_to_local();
            if($ret) echo "\nResult: " . json_encode($ret) . "\n";
            return $ret; // used by applications/terms_maintenance/main.php [Apply Google Sheet to local copy]
        }
        else echo "\nERROR: Unknown task [$task]\n";
        return false;
    }
    private function update_terms_from_googlesheet()
    {   /* 1. download the Google Sheet as TSV (or use "file": a local TSV, e.g. for tests)
           2. build CONTENT_RESOURCE_LOCAL_PATH/Terms_maintenance/terms.tsv: the 12 published columns, all rows, every line ending in "\n"
              (Dec 23, 2026: LF only, as all our .tsv files; was CRLF with no trailing newline, the format of the Data Managers' file on Zenodo).
              An unchanged sheet is still "identical" to Zenodo's file: compared by content, line endings ignored (content_md5()), so nothing is uploaded.
           3. QC; 4. errors -> report, nothing uploaded; 5. no errors -> upload (not in a dry run)
           Returns array('rows', 'errors', 'warnings', 'report', 'uploaded', 'source'), or false. 'source' = the sheet download (or "file") used. */
        $dry_run = !empty($this->param['dry_run_YN']);
        $publish = !empty($this->param['publish']);
        if(!is_dir($this->work_dir) && !mkdir($this->work_dir, 0755, true) && !is_dir($this->work_dir)) { echo "\nERROR: Cannot create the folder [$this->work_dir]\n"; return false; }
        // one run at a time (e.g. two clicks on the web page): a second run waits here until the first one is done.
        // Otherwise both would use the same file names (same second) and get in each other's way. The lock is released when this function returns.
        $lock = fopen($this->work_dir . ".terms_mtce.lock", 'c');
        if(!$lock || !flock($lock, LOCK_EX)) { echo "\nERROR: Cannot lock [{$this->work_dir}.terms_mtce.lock]\n"; return false; }
        // 1.
        if(!empty($this->param['file'])) {
            $source = $this->param['file'];
            if(!is_file($source)) { echo "\nERROR: No file [$source]\n"; return false; }
            echo "\nUsing the local file: [$source]\n";
        }
        else {
            $source = $this->work_dir . "terms_googlesheet_" . date("Ymd_His") . ".tsv";
            $url = "https://docs.google.com/spreadsheets/d/" . self::GOOGLE_SHEET_ID . "/export?format=tsv";
            echo "\nDownloading the Google Sheet: [$url]\n";
            if(!$this->download_url_to_file($url, $source)) { echo "ERROR: Cannot download the Google Sheet. Nothing was uploaded.\n"; return false; }
            echo "Saved as: [$source]\n";
            self::keep_latest(self::SHEET_RE, self::KEEP_LATEST);
        }
        $text = file_get_contents($source);
        if(ltrim($text) !== '' && ltrim($text)[0] === '<') { // e.g. a Google login page, if the sheet is no longer shared
            echo "ERROR: [$source] is a web page, not a TSV. Is the Google Sheet still shared ('anyone with the link')? Nothing was uploaded.\n"; return false;
        }
        $lines  = explode("\n", $text);
        $header = explode("\t", rtrim($lines[0], "\r"));
        $col    = array(); // published column => its position in the sheet (found by name, so the sheet's column order may change)
        foreach(self::COLUMNS as $name) { $i = array_search($name, $header, true); if($i !== false) $col[$name] = $i; }
        $missing = array_values(array_diff(self::COLUMNS, array_keys($col)));
        if($missing) {
            foreach($missing as $name) self::add('ERROR', 'header', 1, '', '', '', $name, '', "column [$name] is missing from the header");
            return self::finish(0, false, $dry_run, $publish);
        }
        // 2. rows: sheet_row => array(column => value); blank lines dropped
        $rows = array();
        foreach($lines as $i => $line) {
            if($i == 0) continue;
            $line = rtrim($line, "\r");
            if(trim($line) === '') continue;
            $values = explode("\t", $line);
            if(count($values) != count($header)) self::add('ERROR', 'header', $i + 1, '', '', '', '', mb_substr($line, 0, 200),
                                                         count($values) . " fields, the header has " . count($header) . " (a tab or a line break inside a cell?)");
            $rec = array();
            foreach(self::COLUMNS as $name) $rec[$name] = $values[$col[$name]] ?? '';
            $rows[$i + 1] = $rec; // as numbered in the Google Sheet (header = row 1)
        }
        $out = array(implode("\t", self::COLUMNS));
        foreach($rows as $rec) $out[] = implode("\t", $rec);
        $terms_tsv = $this->work_dir . "terms.tsv";
        $tmp = "$terms_tsv.tmp." . getmypid(); // write to a temp file first, so a failed write can't leave a half-written TSV
        if(file_put_contents($tmp, implode("\n", $out) . "\n") === false || !rename($tmp, $terms_tsv)) { @unlink($tmp); echo "ERROR: Cannot write [$terms_tsv]\n"; return false; }
        echo "Built: [$terms_tsv] (" . number_format(count($rows)) . " rows, " . count(self::COLUMNS) . " columns)\n";

        // 3. QC
        if(($zenodo = self::get_zenodo_terms()) === false) return false;
        $changes = self::changes_from_zenodo($rows, $zenodo['rows']); // (Dec 4, 2026) what the check found changed, said in the log and on the page
        self::qc($rows, $zenodo['dup_groups']);
        $ret = self::finish(count($rows), $terms_tsv, $dry_run, $publish, $zenodo);
        if($ret) { $ret['source'] = $source; $ret['changes'] = $changes; $ret['terms_md5'] = md5_file($terms_tsv); } // terms_md5: the terms.tsv built (Dec 19, 2026)
        return $ret;
    }
    private function qc($rows, $zenodo_dup_groups)
    {
        $by_uri = array(); $by_name_type = array();
        foreach($rows as $r => $rec) {
            [$name, $type, $uri] = array($rec['name'], $rec['type'], $rec['uri']);
            // #3/#4 primary fields not blank
            foreach(self::PRIMARY_FIELDS as $f) if(trim($rec[$f]) === '') self::add('ERROR', 'blank primary field', $r, $uri, $name, $type, $f, $rec[$f], "[$f] is blank");
            // leading/trailing spaces in a checked field
            foreach(array_unique(array_merge(self::PRIMARY_FIELDS, self::URI_FIELDS, self::BOOLEAN_FIELDS)) as $f) {
                $v = $rec[$f];
                if(trim($v) !== '' && preg_match('/^[\s\p{Z}]|[\s\p{Z}]$/u', $v)) self::add('ERROR', 'leading/trailing space', $r, $uri, $name, $type, $f, $v, "[$f] starts or ends with a space");
            }
            // #5 / #6 URI fields
            foreach(self::URI_FIELDS as $f) {
                $v = $rec[$f];
                if(trim($v) === '') continue;
                if(in_array($f, self::MULTI_URI_FIELDS)) {
                    if(preg_match('/[,;]/', $v)) self::add('ERROR', 'separator', $r, $uri, $name, $type, $f, $v, "[$f] separator must be | (found , or ;)");
                    foreach(explode("|", $v) as $k => $part) {
                        if($part === '') { self::add('ERROR', 'separator', $r, $uri, $name, $type, $f, $v, "[$f] has an empty value (|| or a leading/trailing |)"); continue; }
                        if($msg = self::uri_problem($part)) self::add('ERROR', 'not a URI', $r, $uri, $name, $type, $f, $v, "[$f] value " . ($k + 1) . " [$part]: $msg");
                    }
                }
                elseif($msg = self::uri_problem($v)) self::add('ERROR', 'not a URI', $r, $uri, $name, $type, $f, $v, "[$f]: $msg");
            }
            // #7 boolean fields
            foreach(self::BOOLEAN_FIELDS as $f) if(!in_array($rec[$f], array('', 'TRUE', 'FALSE'), true)) self::add('ERROR', 'boolean', $r, $uri, $name, $type, $f, $rec[$f], "[$f] must be TRUE, FALSE or blank");
            // #8 [type] is one of the valid types (exact match; a blank type is already reported above)
            if(trim($type) !== '' && !in_array($type, self::TYPES, true)) self::add('ERROR', 'invalid type', $r, $uri, $name, $type, 'type', $type, "[type] must be one of: " . implode(", ", self::TYPES));
            if($uri !== '') $by_uri[$uri][] = $r;
            if($name !== '' && $type !== '') $by_name_type["$name\t$type"][] = $r;
        }
        // #1 uri unique
        foreach($by_uri as $uri => $rs) {
            if(count($rs) < 2) continue;
            foreach($rs as $r) self::add('ERROR', 'duplicate uri', $r, $uri, $rows[$r]['name'], $rows[$r]['type'], 'uri', $uri, "[uri] is on " . count($rs) . " rows: " . implode(", ", $rs));
        }
        // #9 [parent uris]: a parent must be a term in this file, of the same [type] as the row
        foreach($rows as $r => $rec) {
            if(trim($rec['parent uris']) === '' || trim($rec['type']) === '') continue;
            foreach(explode("|", $rec['parent uris']) as $part) {
                if($part === '') continue; // already reported as a separator error
                if(!isset($by_uri[$part])) {
                    self::add('ERROR', 'parent uri not in the Terms file', $r, $rec['uri'], $rec['name'], $rec['type'], 'parent uris', $part, "parent [$part] is not a [uri] in the Terms file, so its type can't be checked");
                    continue;
                }
                $parent_types = array_values(array_unique(array_map(fn($pr) => $rows[$pr]['type'], $by_uri[$part])));
                if($parent_types != array($rec['type'])) self::add('ERROR', 'parent of a different type', $r, $rec['uri'], $rec['name'], $rec['type'], 'parent uris', $part,
                    "parent [$part] (row " . implode(", ", $by_uri[$part]) . ") is of type [" . implode("/", $parent_types) . "], this row is [{$rec['type']}]: parents must be of the same type");
            }
        }
        // #2 name + type unique; a duplicate already in Zenodo's latest file (same group, no new uri) is only a warning
        foreach($by_name_type as $key => $rs) {
            if(count($rs) < 2) continue;
            [$name, $type] = explode("\t", $key, 2);
            $uris = array_map(fn($r) => $rows[$r]['uri'], $rs);
            $existing = isset($zenodo_dup_groups[$key]) && !array_diff($uris, $zenodo_dup_groups[$key]);
            foreach($rs as $r) self::add($existing ? 'WARNING' : 'ERROR', $existing ? 'duplicate name+type (already on Zenodo)' : 'duplicate name+type (new)',
                                         $r, $rows[$r]['uri'], $name, $type, 'name+type', "$name | $type",
                                         "[name]+[type] is on " . count($rs) . " rows: " . implode(", ", $rs) . ($existing ? " -- already a duplicate in Zenodo's latest file" : ''));
        }
    }
    private function uri_problem($v)
    {   // '' if $v is a valid URI (http:// or https://, a host, no whitespace or hidden characters), else what's wrong
        if(preg_match('/[\s\p{Z}\p{C}]/u', $v, $m, PREG_OFFSET_CAPTURE)) {
            $cp = mb_ord($m[0][0], 'UTF-8');
            $names = array(0x20 => 'space', 0xA0 => 'non-breaking space', 0x09 => 'tab', 0x200B => 'zero-width space', 0xFEFF => 'byte order mark');
            return sprintf("contains U+%04X%s at position %d", $cp, isset($names[$cp]) ? " ({$names[$cp]})" : '', mb_strlen(substr($v, 0, $m[0][1]), 'UTF-8') + 1);
        }
        if(!preg_match('#^https?://[^/?\#]+#i', $v)) return "not a URI (must start with http:// or https://, then a host)";
        return '';
    }
    private function get_zenodo_terms()
    {   // Zenodo's latest Terms version (fresh): its terms file is downloaded to a temp file (deleted afterwards) to find its name+type duplicate groups.
        // Returns array('record_id', 'checksum', 'dup_groups' => array("name\ttype" => array(uri, ...))), or false.
        $concept_id = $this->main_datasets['Terms_conceptID'];
        if(!($latest = $this->get_zenodo_info_using_conceptID($concept_id, 0))) { echo "ERROR: Cannot get the latest Terms version from Zenodo\n"; return false; }
        if(!($file = self::zenodo_terms_file($latest))) return false;
        if(!($tmp = $this->fetch_zenodo_terms_file($file))) return false; // (Dec 24, 2026) unzipped if it is term.tsv.gz
        $text = file_get_contents($tmp); $plain_md5 = md5($text); unlink($tmp);
        $content_md5 = self::content_md5($text); // (Dec 23, 2026) for 'identical_to_zenodo': our terms.tsv is LF, theirs may be CRLF
        $lines = explode("\n", $text);
        $h = explode("\t", rtrim($lines[0], "\r"));
        [$in, $it, $iu] = array(array_search('name', $h), array_search('type', $h), array_search('uri', $h));
        $groups = array(); $n = 0; $rows = array(); // $rows: every term, as array(column => value), for changes_from_zenodo()
        foreach($lines as $i => $line) {
            if($i == 0 || trim($line) === '') continue;
            $v = explode("\t", rtrim($line, "\r")); $n++;
            $groups[($v[$in] ?? '') . "\t" . ($v[$it] ?? '')][] = $v[$iu] ?? '';
            $rec = array(); foreach(self::COLUMNS as $name) { $k = array_search($name, $h, true); $rec[$name] = $k === false ? '' : ($v[$k] ?? ''); }
            $rows[] = $rec;
        }
        echo "Zenodo's latest Terms: record {$latest['id']}, [" . basename($file['key']) . "] " . number_format($n) . " rows\n";
        return array('record_id' => (string) $latest['id'], 'checksum' => strtolower((string) $file['checksum']), 'content_md5' => $content_md5, 'rows' => $rows,
                     'plain_md5' => $plain_md5, 'file_name' => basename($file['key']), 'keys' => array_map('basename', array_column($latest['files'], 'key')), // (Dec 24, 2026)
                     'dup_groups' => array_filter($groups, fn($uris) => count($uris) > 1));
    }
    static function content_md5($text)
    {   // (Dec 23, 2026) md5 of a TSV's content, line endings ignored: CRLF or LF, a final newline or not. Our terms.tsv (LF, final "\n") and the
        // Data Managers' file on Zenodo (CRLF, no final newline) with the same rows give the same value.
        return md5(rtrim(str_replace("\r\n", "\n", (string) $text), "\n"));
    }
    const CHANGE_EXAMPLES = 500; // every change is listed, in the log and on the page (Dec 4, 2026: all, not 5 examples); a cap only for a sheet rewritten in bulk
    private function changes_from_zenodo($rows, $zenodo_rows)
    {   /* (Dec 4, 2026) the Google Sheet vs Zenodo's latest Terms file, term by term (matched by [uri]): new, changed and removed terms,
           each one listed (up to CHANGE_EXAMPLES of each kind). Before, a check that passed said only "no errors", so a sheet that the Data Manager had
           updated looked the same as one she hadn't touched. Printed in the log; the page shows it from $ret['changes'].
           Returns array('new' => n, 'changed' => n, 'removed' => n, 'examples' => array('new' => [...], 'changed' => [...], 'removed' => [...])).
           An example: array('row' => sheet row or '', 'name', 'type', 'uri', 'fields' => array(column => array(old, new)) for a changed term). */
        $z = array(); foreach($zenodo_rows as $rec) if(!isset($z[$rec['uri']])) $z[$rec['uri']] = $rec; // a duplicate uri: the first one (QC reports duplicates)
        $seen = array(); $c = array('new' => 0, 'changed' => 0, 'removed' => 0, 'examples' => array('new' => array(), 'changed' => array(), 'removed' => array()));
        $ex = function($kind, $r, $rec, $fields = array()) use (&$c) {
            $c[$kind]++;
            if(count($c['examples'][$kind]) < self::CHANGE_EXAMPLES) $c['examples'][$kind][] = array('row' => $r, 'name' => $rec['name'], 'type' => $rec['type'], 'uri' => $rec['uri'], 'fields' => $fields);
        };
        foreach($rows as $r => $rec) {
            if(isset($seen[$rec['uri']])) continue; $seen[$rec['uri']] = 1;
            if(!isset($z[$rec['uri']])) { $ex('new', $r, $rec); continue; }
            $fields = array(); foreach(self::COLUMNS as $f) if($rec[$f] !== $z[$rec['uri']][$f]) $fields[$f] = array($z[$rec['uri']][$f], $rec[$f]);
            if($fields) $ex('changed', $r, $rec, $fields);
        }
        foreach($z as $uri => $rec) if(!isset($seen[$uri])) $ex('removed', '', $rec);
        echo "\nChanges from Zenodo's latest: " . number_format($c['new']) . " new, " . number_format($c['changed']) . " changed, " . number_format($c['removed']) . " removed term(s)\n";
        foreach(array('new', 'changed', 'removed') as $kind) foreach($c['examples'][$kind] as $e) echo "    $kind: " . self::change_text($e) . "\n";
        return $c;
    }
    static function change_text($e)
    {   // one example as plain text, e.g. "row 645, body cavity [value] http://purl.obolibrary.org/obo/UBERON_0002323: type metadata -> value"
        $cut = fn($v) => $v === '' ? '(blank)' : (mb_strlen($v) > 60 ? mb_substr($v, 0, 57) . '...' : $v);
        $s = ($e['row'] !== '' ? "row {$e['row']}, " : '') . "{$e['name']} [{$e['type']}] {$e['uri']}";
        if($e['fields']) $s .= ": " . implode("; ", array_map(fn($f, $v) => "$f " . $cut($v[0]) . " -> " . $cut($v[1]), array_keys($e['fields']), $e['fields']));
        return $s;
    }
    private function add($severity, $check, $row, $uri, $name, $type, $field, $value, $message)
    {   // one QC finding = one report row; tabs and line breaks in values are replaced, so the report stays a valid TSV
        $clean = fn($s) => str_replace(array("\t", "\r", "\n"), ' ', (string) $s);
        $this->report[] = array_map($clean, array($severity, $check, $row, $uri, $name, $type, $field, $value, $message));
    }
    private function keep_latest($regex, $keep)
    {   // delete all but the newest $keep files in work_dir whose names match $regex exactly (the timestamps in the names sort oldest -> newest).
        // Called while the run holds the lock.
        $files = array_values(array_filter(scandir($this->work_dir) ?: array(), fn($f) => preg_match($regex, $f) && is_file($this->work_dir . $f)));
        sort($files, SORT_STRING);
        $old = array_slice($files, 0, max(0, count($files) - $keep));
        $n = 0; foreach($old as $f) if(unlink($this->work_dir . $f)) $n++;
        if($n) echo "Removed $n old file(s) like [" . $old[0] . "]: only the newest $keep are kept.\n";
    }
    private function finish($n_rows, $terms_tsv, $dry_run, $publish, $zenodo = null)
    {   // 4. report if any ERROR; 5. else upload (not in a dry run)
        $errors   = array_values(array_filter($this->report, fn($x) => $x[0] == 'ERROR'));
        $warnings = array_values(array_filter($this->report, fn($x) => $x[0] == 'WARNING'));
        $ret = array('rows' => $n_rows, 'errors' => count($errors), 'warnings' => count($warnings), 'report' => null, 'uploaded' => false,
                     // our terms.tsv = Zenodo's latest file: (Dec 23, 2026) the same content, line endings ignored (was: the same md5, byte for byte)
                     'identical_to_zenodo' => $zenodo && $terms_tsv && ($zenodo['content_md5'] ?? '') === self::content_md5(file_get_contents($terms_tsv)),
                     'zenodo_record' => $zenodo ? (string) $zenodo['record_id'] : '', 'local_record' => $this->local_record_id(), // local: our copy in TB_files/
                     'zenodo_md5' => $zenodo ? $zenodo['plain_md5'] : '', 'local_md5' => $this->local_terms_md5(), // (Dec 6, 2026) same content, not only the same record ID
                                                                                                                     // (Dec 24, 2026) the md5 of Zenodo's file unzipped (term.tsv.gz)
                     'local_from_sheet' => $this->local_from_sheet()); // (Dec 19, 2026) our copy is a Google Sheet applied with apply_googlesheet_to_local(), or null
        if($ret['zenodo_record'] !== '') echo "Our local copy (TB_files, used by the pipelines): " . ($ret['local_record'] === '' ? "none yet" : "record {$ret['local_record']}")
                                           . ($ret['local_record'] === $ret['zenodo_record'] ? ", Zenodo's latest" : "; Zenodo's latest is record {$ret['zenodo_record']}: download it")
                                           . ($ret['local_record'] === $ret['zenodo_record'] ? self::md5_text($ret) : self::sheet_text($ret['local_from_sheet'])) . "\n";
        $by_check = array(); foreach($this->report as $x) @$by_check["$x[0]: $x[1]"]++;
        ksort($by_check);
        echo "\nQC:\n"; if(!$by_check) echo "    no problems found\n";
        foreach($by_check as $k => $n) echo "    $k: " . number_format($n) . " row(s)\n";
        if($errors) {
            $ret['report'] = $this->work_dir . "Terms_file_errors_" . date("Y-m-d-H-i") . ".tsv";
            $lines = array("severity\tcheck\tsheet_row\turi\tname\ttype\tfield\tvalue\tmessage");
            foreach(array_merge($errors, $warnings) as $x) $lines[] = implode("\t", $x);
            file_put_contents($ret['report'], implode("\n", $lines) . "\n");
            self::keep_latest(self::REPORT_RE, self::KEEP_REPORTS);
            foreach(array_slice($errors, 0, 10) as $x) echo "    row $x[2]: $x[8]\n";
            echo "\nQC failed: " . number_format(count($errors)) . " error(s). Report: [{$ret['report']}]\nNothing was uploaded.\n";
            return $ret;
        }
        echo "\nQC passed" . ($warnings ? " (" . number_format(count($warnings)) . " warning(s): name+type duplicates already in Zenodo's latest file)" : '') . ".\n";
        if($ret['identical_to_zenodo']) echo "The file is identical to Zenodo's latest version (record {$zenodo['record_id']}): there's nothing to upload.\n";
        if($dry_run) { echo "Dry run: nothing was uploaded.\n"; return $ret; }
        if($ret['identical_to_zenodo']) return $ret;
        $options = array('filename' => self::ZENODO_FILENAME, 'publish' => $publish, 'tool' => 'Terms Maintenance'); // 'tool': a line at the bottom of Zenodo's description
        if(isset($this->param['version'])) $options['version'] = (string) $this->param['version'];
        // (Dec 24, 2026) uploaded gzipped, as term.tsv.gz (make_gz_of_file(): the same terms always give the same .gz); the old terms_1.0.tsv leaves the new version
        $tmp_dir = sys_get_temp_dir() . "/terms_upload_" . getmypid() . "_" . mt_rand();
        $gz = "$tmp_dir/" . self::ZENODO_FILENAME;
        if(!@mkdir($tmp_dir, 0775, true) || !self::make_gz_of_file($terms_tsv, $gz)) { @unlink($gz); @rmdir($tmp_dir); echo "ERROR: Cannot gzip [$terms_tsv]. Nothing was uploaded.\n"; return $ret; }
        echo "Gzipped terms.tsv (" . number_format(filesize($terms_tsv)) . " bytes) to [" . self::ZENODO_FILENAME . "] (" . number_format(filesize($gz)) . " bytes): [" . self::ZENODO_FILENAME . "] is what goes to Zenodo\n";
        $old = array_values(array_filter($zenodo['keys'] ?? array(), fn($k) => $k !== self::ZENODO_FILENAME && (in_array($k, self::OLD_ZENODO_FILENAMES) || self::zenodo_upload_name($k) === self::ZENODO_FILENAME)));
        foreach($old as $k) echo "[$k] will be removed from the new version (replaced by [" . self::ZENODO_FILENAME . "])\n";
        if($old) $options['remove_files'] = $old;
        $up = $this->upload_new_version_to_zenodo($this->main_datasets['Terms_conceptID'], $gz, $options);
        @unlink($gz); @rmdir($tmp_dir);
        $ret['uploaded'] = $up ? ($up['published'] ? "published record " . $up['record_id'] : "draft " . $up['draft_url']) : false;
        if($up && $up['published']) {
            $this->refresh_local_copy($terms_tsv, (string) $up['record_id']);
            $ret['local_record'] = $this->local_record_id(); $ret['zenodo_record'] = (string) $up['record_id'];
            $ret['local_md5'] = $this->local_terms_md5(); $ret['zenodo_md5'] = md5_file($terms_tsv); // what we published is Zenodo's latest file
        }
        return $ret;
    }
    private function compare_local_to_zenodo()
    {   /* (Dec 6, 2026) [Compare local terms to Zenodo]: our local Terms copy in TB_files/ (used by the pipelines) vs Zenodo's latest version.
           Equal = same record ID (TB_files/22776577.record_id) and same content (our terms_1.0.tsv's md5 = the md5 Zenodo gives): nothing is downloaded.
           Not equal: Zenodo's terms_1.0.tsv is downloaded, its md5 checked, and it overwrites our file (the old one kept as .bak_YYYY-MM-DD, refresh_local_copy()).
           Not generate_csv_new_model.php download_only: it skips a record it already has, so it can't fix "same record, other content".
           (Dec 24, 2026) A gzipped Zenodo file (term.tsv.gz, the new name) is compared by what it unzips to: it is downloaded first (about
           0.5 MB), its md5 checked, then unzipped; 'zenodo_md5' is the md5 of the unzipped file. A plain one (terms_1.0.tsv) as before.
           Never touches the Google Sheet, never uploads. Returns the result array, or false on an error. */
        $dry_run = !empty($this->param['dry_run_YN']);
        $concept_id = $this->main_datasets['Terms_conceptID'];
        echo "\nComparing our local Terms copy (TB_files, used by the pipelines) with Zenodo's latest version (concept $concept_id)...\n";
        if(!($latest = $this->get_zenodo_info_using_conceptID($concept_id, 0))) { echo "ERROR: Cannot get the latest Terms version from Zenodo\n"; return false; }
        if(!($file = self::zenodo_terms_file($latest))) return false;
        $zname = basename($file['key']); $plain = null; // (Dec 24, 2026) $plain: Zenodo's file, downloaded and unzipped (a temp file)
        $record_id = (string) $latest['id']; $zenodo_md5 = preg_replace('/^md5:/', '', strtolower((string) $file['checksum']));
        if(str_ends_with(strtolower($zname), '.gz')) { // (Dec 24, 2026) compared by what it unzips to
            echo "Zenodo's [$zname] is gzipped: downloading it to compare what it unzips to...\n";
            if(!($plain = $this->fetch_zenodo_terms_file($file))) return false;
            $zenodo_md5 = md5_file($plain);
        }
        $ret = array('equal' => false, 'downloaded' => false, 'zenodo_record' => $record_id, 'local_record_before' => $this->local_record_id(),
                     'zenodo_md5' => $zenodo_md5, 'local_md5_before' => $this->local_terms_md5(), 'backup' => '',
                     'from_sheet_before' => $this->local_from_sheet()); // (Dec 19, 2026) a Google Sheet applied locally: replaced too, if not equal
        $ret['local_record'] = $ret['local_record_before']; $ret['local_md5'] = $ret['local_md5_before'];
        echo "Zenodo's latest: record $record_id, [$zname] " . ($plain ? "unzips to md5" : "md5") . " $zenodo_md5\n";
        echo "Our local copy:  " . ($ret['local_record'] === '' ? "no record ID" : "record {$ret['local_record']}") . ", "
           . ($ret['local_md5'] === '' ? "no Terms file found" : "[" . $this->local_terms_file() . "] md5 {$ret['local_md5']}") . "\n";
        if($ret['local_record'] === $record_id && $ret['local_md5'] === $zenodo_md5) {
            $ret['equal'] = true;
            echo "\nEqual: our local Terms file is Zenodo's latest version (record $record_id), same content. " . ($plain ? "Nothing was changed.\n" : "Nothing to download.\n");
            if($plain) unlink($plain);
            return $ret;
        }
        $why = array();
        if($ret['local_record'] !== $record_id) $why[] = $ret['local_record'] === '' ? "our record ID is missing" : "our record is {$ret['local_record']}, Zenodo's latest is $record_id";
        if($ret['local_md5'] === '') $why[] = "our Terms file is missing";
        elseif($ret['local_md5'] !== $zenodo_md5) $why[] = "the content differs (md5)";
        if($ret['from_sheet_before']) $why[] = "our copy is the Google Sheet applied on " . $ret['from_sheet_before']['applied'] . " (not on Zenodo): it will be replaced by Zenodo's latest";
        echo "\nNot equal: " . implode("; ", $why) . ".\n";
        if($dry_run) { if($plain) unlink($plain); echo "Dry run: our local copy was not changed" . ($plain ? '' : ", nothing was downloaded") . ".\n"; return $ret; }
        if(!$plain) {
            echo "Downloading Zenodo's [$zname] (record $record_id)...\n";
            if(!($plain = $this->fetch_zenodo_terms_file($file))) { echo "Our local copy was not changed.\n"; return false; }
        }
        $ok = $this->refresh_local_copy($plain, $record_id); unlink($plain);
        if(!$ok) return false;
        $dest = $this->terms_dest(); $bak = "$dest.bak_" . date("Y-m-d");
        $ret['backup'] = $ret['local_md5_before'] !== '' && is_file($bak) ? $bak : '';
        $ret['local_record'] = $this->local_record_id(); $ret['local_md5'] = $this->local_terms_md5();
        $ret['downloaded'] = $ret['local_record'] === $record_id && $ret['local_md5'] === $zenodo_md5;
        echo $ret['downloaded'] ? "Done: our local Terms file is now Zenodo's latest version (record $record_id), same content (md5 $zenodo_md5).\n"
                                : "ERROR: after the download, our local copy is still not Zenodo's latest (record {$ret['local_record']}, md5 {$ret['local_md5']}).\n";
        return $ret['downloaded'] ? $ret : false;
    }
    private static function zenodo_terms_file($latest)
    {   // (Dec 24, 2026) the Terms file of a Zenodo version: term.tsv.gz (the new name), else terms_1.0.tsv (older versions). Its files entry, or false.
        foreach(array_merge(array(self::ZENODO_FILENAME), self::OLD_ZENODO_FILENAMES) as $name)
            foreach($latest['files'] as $f) if(basename($f['key']) === $name) return $f;
        echo "ERROR: Zenodo's latest Terms version (record {$latest['id']}) has no [" . implode('] or [', array_merge(array(self::ZENODO_FILENAME), self::OLD_ZENODO_FILENAMES)) . "]\n";
        return false;
    }
    private function fetch_zenodo_terms_file($file)
    {   /* (Dec 24, 2026) a Zenodo Terms file ($file: a files entry of zenodo_terms_file()) downloaded to a temp file, its md5 checked with Zenodo's,
           and unzipped when it is a .gz (term.tsv.gz). Returns the path of the plain temp file (the caller deletes it), or false. */
        $name = basename($file['key']);
        $tmp = tempnam(sys_get_temp_dir(), 'terms_zenodo_');
        if(!$this->download_url_to_file($file['url'], $tmp)) { @unlink($tmp); echo "ERROR: Cannot download Zenodo's [$name]\n"; return false; }
        $want = preg_replace('/^md5:/', '', strtolower((string) ($file['checksum'] ?? '')));
        if($want !== '' && ($got = md5_file($tmp)) !== $want) { unlink($tmp); echo "ERROR: The downloaded [$name]'s md5 ($got) isn't Zenodo's ($want)\n"; return false; }
        if(!str_ends_with(strtolower($name), '.gz')) return $tmp;
        $plain = "$tmp.tsv";
        $ok = self::extract_gz_file($tmp, $plain); unlink($tmp);
        if(!$ok) { @unlink($plain); echo "ERROR: Cannot unzip Zenodo's [$name]\n"; return false; }
        return $plain;
    }
    protected function record_id_file()
    {   // TB_files/22776577.record_id: the Zenodo record of our local Terms copy (protected: a test points it elsewhere)
        return rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/" . $this->main_datasets['Terms_conceptID'] . ".record_id";
    }
    protected function terms_dest()
    {   // where our local Terms file is (or goes): TB_files/22776577_Terms/input_files/terms_1.0.tsv; '' if the folder isn't found (protected: a test points it elsewhere)
        $local = $this->get_generic_file_path($this->main_datasets['Terms_conceptID'], 'terms');
        return $local ? dirname($local) . "/" . self::LOCAL_FILENAME : ''; // (Dec 24, 2026) LOCAL_FILENAME, was ZENODO_FILENAME (the same name then)
    }
    function local_record_id()
    {   // the Zenodo version (record ID) of our local Terms copy in TB_files/ (used by the pipelines), '' if none
        $file = $this->record_id_file();
        return is_file($file) ? trim(file_get_contents($file)) : '';
    }
    function local_terms_file()
    {   // (Dec 6, 2026) our local Terms file in TB_files/ (TB_files/22776577_Terms/input_files/terms_1.0.tsv), '' if not found
        return ($f = $this->terms_dest()) !== '' && is_file($f) ? $f : '';
    }
    function local_terms_md5()
    {   // (Dec 6, 2026) md5 of our local Terms file, compared with the md5 Zenodo gives for its file: the record ID alone doesn't
        // show a file edited by hand, or a download that didn't finish. '' if the file isn't found.
        return ($f = $this->local_terms_file()) !== '' ? md5_file($f) : '';
    }
    static function md5_text($ret)
    {   // (Dec 6, 2026) for the log: does our local file have the same content (md5) as Zenodo's latest file?
        if(($ret['zenodo_md5'] ?? '') === '') return '';
        if(($ret['local_md5'] ?? '') === '') return ", but our local Terms file was not found: download it again";
        if(!empty($ret['local_from_sheet'])) return self::sheet_text($ret['local_from_sheet']); // (Dec 19, 2026) differs on purpose: the Google Sheet applied locally
        return $ret['local_md5'] === $ret['zenodo_md5'] ? ", same content (md5 {$ret['local_md5']})"
             : ", but its content differs from Zenodo's file (md5 {$ret['local_md5']}, Zenodo's {$ret['zenodo_md5']}): download it again";
    }
    static function sheet_text($m)
    {   // (Dec 19, 2026) for the log: our local copy is a Google Sheet applied with apply_googlesheet_to_local() ($m = local_from_sheet()), '' if not
        if(!$m) return '';
        return ", the Google Sheet applied on {$m['applied']} (" . basename($m['sheet']) . "), not on Zenodo yet: " . self::changes_count_text($m['changes']);
    }
    static function changes_count_text($c)
    {   // only the kinds there are, e.g. "2 new terms", "1 new and 3 changed terms", "1 changed term"
        $parts = array(); $n = 0;
        foreach(array('new', 'changed', 'removed') as $k) if(($x = (int) ($c[$k] ?? 0)) > 0) { $parts[] = number_format($x) . " $k"; $n += $x; }
        if(!$parts) return "no changed terms";
        $last = array_pop($parts);
        return ($parts ? implode(", ", $parts) . " and " : '') . $last . ($n == 1 ? " term" : " terms");
    }
    static function apply_command($file = '')
    {   // (Dec 19, 2026) = [Apply Google Sheet to local copy]; $file: the checked sheet download (the page passes it), else the sheet is downloaded again
        return "php do_terms_mtce.php _ '{\"task\": \"apply_googlesheet_to_local\"" . ($file !== '' ? ", \"file\": \"$file\"" : '') . "}'";
    }
    protected function sheet_marker_file()
    {   // (Dec 19, 2026) TB_files/22776577.from_googlesheet.json: written when a Google Sheet becomes our local copy (protected: a test points it elsewhere)
        return dirname($this->record_id_file()) . "/" . $this->main_datasets['Terms_conceptID'] . ".from_googlesheet.json";
    }
    function local_from_sheet()
    {   /* (Dec 19, 2026) is our local Terms copy a Google Sheet applied with apply_googlesheet_to_local()? Returns the marker (array: sheet, applied,
           based_on_record, md5, changes) or null. The marker counts only while our copy is still exactly that file on that record: same md5, and
           TB_files/22776577.record_id still the record it was based on. A later download of a new Zenodo version (generate_csv_new_model.php download_only,
           which doesn't know the marker) changes both, so the marker no longer counts, with no change needed there. */
        $f = $this->sheet_marker_file();
        if(!is_file($f) || !is_array($m = json_decode((string) file_get_contents($f), true))) return null;
        if(($m['md5'] ?? '') === '' || ($m['md5'] ?? '') !== $this->local_terms_md5() || (string) ($m['based_on_record'] ?? '') !== $this->local_record_id()) return null;
        return $m;
    }
    private function apply_googlesheet_to_local()
    {   /* (Dec 19, 2026) [Apply Google Sheet to local copy]: the Data Managers edited the Google Sheet but didn't publish a new Terms version on Zenodo
           (e.g. only 2 new rows). This makes the Sheet our local Terms copy in TB_files (used by the pipelines) now, without uploading anything.
           1. exactly as the check: download the sheet (or "file": the checked download) -> terms.tsv -> QC (dry run: never uploads)
           2. refused if QC has an error, or if the sheet is identical to Zenodo's latest (nothing to apply: [Compare local terms to Zenodo] / download instead)
           3. terms.tsv overwrites our local terms_1.0.tsv (the old one kept as .bak_YYYY-MM-DD); TB_files/22776577.record_id = Zenodo's latest record,
              the version the sheet's changes are on top of; TB_files/22776577.from_googlesheet.json says so (see local_from_sheet()).
           When the Data Managers publish a new version, the usual download replaces our copy and the marker no longer counts.
           Never touches the Google Sheet, never uploads. Returns the result array, or false. */
        $this->param['dry_run_YN'] = 1; unset($this->param['publish']); // a check, never an upload
        echo "\nApplying the Google Sheet to our local Terms copy (TB_files, used by the pipelines). Nothing is uploaded to Zenodo.\n";
        $ret = self::update_terms_from_googlesheet();
        if(!$ret) { echo "ERROR: The check could not run. Our local copy was not changed.\n"; return false; }
        $ret['applied'] = false; $ret['backup'] = '';
        $ret['local_record_before'] = $ret['local_record']; $ret['local_md5_before'] = $ret['local_md5']; $ret['from_sheet_before'] = $ret['local_from_sheet'];
        if($ret['errors']) { echo "\nNot applied: QC failed (" . number_format($ret['errors']) . " error(s)). Our local copy was not changed.\n"; return $ret; }
        if($ret['identical_to_zenodo']) {
            echo "\nNot applied: the Google Sheet is identical to Zenodo's latest version (record {$ret['zenodo_record']}), so there's nothing to apply."
               . " To make our local copy Zenodo's latest: " . self::compare_command() . "\n";
            return $ret;
        }
        if($ret['local_md5'] !== '' && $ret['local_md5'] === $ret['terms_md5'] && $ret['local_record'] === $ret['zenodo_record'] && $ret['local_from_sheet']) {
            echo "\nAlready applied: our local copy is already this Google Sheet (md5 {$ret['terms_md5']}). Nothing was changed.\n";
            $ret['applied'] = 'already'; return $ret;
        }
        $terms_tsv = $this->work_dir . "terms.tsv";
        $tmp = tempnam(sys_get_temp_dir(), 'terms_sheet_');
        if(!copy($terms_tsv, $tmp) || md5_file($tmp) !== $ret['terms_md5']) { // e.g. another check rebuilt terms.tsv meanwhile
            @unlink($tmp); echo "ERROR: [$terms_tsv] changed while this ran (another check?). Our local copy was not changed. Please try again.\n"; return false;
        }
        $ok = $this->refresh_local_copy($tmp, $ret['zenodo_record']); unlink($tmp); // also removes an older marker
        if(!$ok) { echo "ERROR: Our local copy was not changed (see above).\n"; return false; }
        $dest = $this->terms_dest(); $bak = "$dest.bak_" . date("Y-m-d");
        $ret['backup'] = $ret['local_md5_before'] !== '' && is_file($bak) ? $bak : '';
        $marker = array('sheet' => basename((string) $ret['source']), 'applied' => date("Y-m-d H:i"), 'based_on_record' => $ret['zenodo_record'],
                        'md5' => $ret['terms_md5'], 'changes' => array('new' => $ret['changes']['new'], 'changed' => $ret['changes']['changed'], 'removed' => $ret['changes']['removed']));
        if(file_put_contents($this->sheet_marker_file(), json_encode($marker, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
            echo "ERROR: Cannot write [" . $this->sheet_marker_file() . "]: our local copy is the Google Sheet, but the page will show it as 'differs from Zenodo'.\n"; return false;
        }
        $ret['local_record'] = $this->local_record_id(); $ret['local_md5'] = $this->local_terms_md5(); $ret['local_from_sheet'] = $this->local_from_sheet();
        $ret['applied'] = $ret['local_md5'] === $ret['terms_md5'] && $ret['local_from_sheet'] !== null;
        echo $ret['applied'] ? "Done: our local Terms file is now the Google Sheet [" . $marker['sheet'] . "] (md5 {$ret['terms_md5']}), on top of Zenodo's record {$ret['zenodo_record']}: "
                               . self::changes_count_text($marker['changes']) . " not on Zenodo yet. When the Data Managers publish a new version, download it as usual.\n"
                             : "ERROR: after applying, our local copy is not the Google Sheet (md5 {$ret['local_md5']}).\n";
        return $ret['applied'] ? $ret : false;
    }
    static function compare_command()
    {   // (Dec 6, 2026) = [Compare local terms to Zenodo]
        return "php do_terms_mtce.php _ '{\"task\": \"compare_local_to_zenodo\"}'";
    }
    static function download_command()
    {   // refreshes our local Terms copy (TB_files) from Zenodo's latest version (22776577 = Terms); static, so the page needs no object
        return "php generate_csv_new_model.php _ '{\"concept_id\": \"22776577\", \"redownload_zip_file_YN\": 1, \"task\": \"download_only\", \"what\": \"Main:Terms file\"}'";
    }
    private function refresh_local_copy($terms_tsv, $record_id)
    {   // after publishing (Nov 29, 2026): what we published IS Zenodo's latest version, so it becomes our local copy in TB_files/
        // (TB_files/22776577_Terms/input_files/terms_1.0.tsv, the old one backed up first), and its record ID is recorded,
        // as References Maintenance does. Before, only the download command was printed, and our copy fell behind (Nov 12, 2026).
        $cmd   = self::download_command();
        $dest  = $this->terms_dest();
        if($dest === '' || $record_id === '') { echo "\nOur local copy (TB_files) was not updated" . ($dest !== '' ? '' : " (not found)") . ". To refresh it:\n$cmd\n"; return false; }
        if(is_file($dest) && !copy($dest, "$dest.bak_" . date("Y-m-d"))) { echo "\nERROR: Cannot back up [$dest]: our local copy was not updated. To refresh it:\n$cmd\n"; return false; }
        if(!copy($terms_tsv, "$dest.tmp") || !rename("$dest.tmp", $dest)) { @unlink("$dest.tmp"); echo "\nERROR: Cannot write [$dest]. To refresh our local copy:\n$cmd\n"; return false; }
        file_put_contents($this->record_id_file(), $record_id);
        if(is_file($this->sheet_marker_file())) unlink($this->sheet_marker_file()); // (Dec 19, 2026) a Zenodo version now: no longer a Google Sheet applied locally
        echo "\nOur local copy (TB_files, used by the pipelines) is now record $record_id: [$dest]" . (is_file("$dest.bak_" . date("Y-m-d")) ? " (the old one: [" . basename($dest) . ".bak_" . date("Y-m-d") . "])" : '') . "\n";
        return true;
    }
}
?>
