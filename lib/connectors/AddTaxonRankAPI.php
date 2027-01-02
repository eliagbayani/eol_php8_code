<?php
namespace php_active_record;
/* Adds a taxonRank column to a taxon.tsv, using Katja's rule (Jan 2, 2027; https://github.com/traitbank/ContentImport/issues/71#issuecomment-8191648605)
   Used by the page applications/add_taxonRank_2taxon_tsv/main.php
   Why: DwCA_MatchTaxa2DH.php tries synonyms and spelling variants only for a taxon whose taxonRank is species or infraspecific.

   The rule is for canonical names, and taxon.tsv has only scientificName (with authors, "subsp." ...), so gnparser gives the canonical name first:
     Genus species               (\p{Lu}[\p{Ll}-]+ [\p{Ll}-]+)               -> species
     Genus species infraspecific (\p{Lu}[\p{Ll}-]+ [\p{Ll}-]+ [\p{Ll}-]+)    -> by the indicator in the name: subspecies, variety or form;
                                                                                any other indicator, or none -> infraspecific name
     anything else                                                           -> blank
   These 5 ranks are in DwCA_MatchTaxa2DH.php's synonym_match_ranks ("forma" isn't, so it's "form").

   Ranks already in the file are kept; only blank ones are filled. Nothing else changes: same rows, order, values and line endings.
   Problems are thrown as \RuntimeException, with a message for the user; then no output file is left.
*/
class AddTaxonRankAPI
{
    const LIST_MAX = 200;                       // names listed per kind in the result
    const MAX_UNZIPPED = 1073741824;            // 1 GB: a .gz may unzip to far more than its own size
    const RANKS = array('species', 'subspecies', 'variety', 'form', 'infraspecific name'); // the ranks given, in display order
    private $indicators = array('subsp.' => 'subspecies', 'ssp.' => 'subspecies', 'var.' => 'variety', 'f.' => 'form', 'fo.' => 'form', 'fa.' => 'form', 'forma' => 'form');

    public function rank_for($simple, $full)
    {   // $simple, $full: gnparser's CanonicalSimple ("Abies alba nebrodensis") and CanonicalFull ("Abies alba subsp. nebrodensis")
        if(preg_match('/^\p{Lu}[\p{Ll}-]+ [\p{Ll}-]+$/Du', $simple)) return 'species';
        if(!preg_match('/^\p{Lu}[\p{Ll}-]+ [\p{Ll}-]+ [\p{Ll}-]+$/Du', $simple)) return '';
        $words = explode(' ', $full);
        return count($words) == 4 ? ($this->indicators[$words[2]] ?? 'infraspecific name') : 'infraspecific name';
    }
    public static function local_name($header)
    {   // "http://rs.tdwg.org/dwc/terms/scientificName", "dwc:scientificName" or "scientificName" -> "scientificname"
        return strtolower(preg_replace('~^.*[/#:]~', '', trim($header)));
    }
    private static function split_eol($line)
    {   // array(the text, its line ending)
        $text = rtrim($line, "\r\n");
        return array($text, substr($line, strlen($text)));
    }
    private static function clean($name)
    {   // one line per name for gnparser
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name));
    }
    private function open($file)
    {   // plain or gzipped; gzopen() reads both
        if(file_get_contents($file, false, null, 0, 2) === "\x1F\x8B") { // gzgets() doesn't report a damaged .gz: it would just stop early
            exec("gzip -t < " . escapeshellarg($file) . " 2>&1", $o, $ret);
            if($ret !== 0) throw new \RuntimeException("The .gz file is damaged or incomplete: it can't be unzipped.");
        }
        $fh = gzopen($file, 'rb');
        if(!$fh) throw new \RuntimeException("The file can't be read.");
        return $fh;
    }
    private function read_header($fh)
    {
        $line = gzgets($fh);
        if($line === false || trim($line) === '') throw new \RuntimeException("The file is empty, or its first line (the header) is blank.");
        [$text, $eol] = self::split_eol($line);
        if(strpos($text, "\r") !== false) throw new \RuntimeException("The file's line endings are the old Mac kind (CR only). Please save it with LF or CRLF line endings.");
        $cols = explode("\t", preg_replace('/^\xEF\xBB\xBF/', '', $text));
        $pos = array(); foreach($cols as $i => $c) { $n = self::local_name($c); if(!isset($pos[$n])) $pos[$n] = $i; }
        if(!isset($pos['scientificname'])) throw new \RuntimeException("The file's header is [" . implode(", ", $cols) . "]. It must be tab-separated and have the column scientificName.");
        return array('text' => $text, 'eol' => $eol, 'n' => count($cols), 'name' => $pos['scientificname'], 'rank' => $pos['taxonrank'] ?? null, 'key' => $pos['taxonkey'] ?? null,
                     'new_header' => preg_replace('/scientificName$/i', 'taxonRank', trim($cols[$pos['scientificname']]))); // same style as the file's: short name or URI
    }
    private function ranks($names)
    {   // $names: unique non-blank names; returns name => rank. One gnparser run for all names, as in DwCA_MatchTaxa2DH.php
        if(!$names) return array();
        $in = tempnam(sys_get_temp_dir(), 'rank_in_'); $out = tempnam(sys_get_temp_dir(), 'rank_out_');
        try {
            if(file_put_contents($in, implode("\n", $names) . "\n") === false) throw new \RuntimeException("The list of names for gnparser can't be written.");
            exec("gnparser -f tsv -j 8 < " . escapeshellarg($in) . " 2>/dev/null > " . escapeshellarg($out), $o, $ret);
            if($ret !== 0) throw new \RuntimeException("gnparser, which reads the names, failed (code $ret). It may not be installed on this server.");
            $fh = fopen($out, 'r'); fgets($fh); // its header
            $ranks = array(); $i = 0; $total = count($names);
            while(($line = fgets($fh)) !== false) {
                $c = explode("\t", rtrim($line, "\r\n")); // Id, Verbatim, Cardinality, CanonicalStem, CanonicalSimple, CanonicalFull, ...
                $name = $names[$i++] ?? null;
                if($name === null || count($c) < 6 || (strpos($name, '"') === false && $c[1] !== $name)) { $i = -1; break; } // not the same names in the same order
                $ranks[$name] = $this->rank_for($c[4], $c[5]);
            }
            fclose($fh);
            if($i !== $total) throw new \RuntimeException("gnparser didn't return the same names it was given, so the ranks can't be trusted.");
            return $ranks;
        }
        finally { @unlink($in); @unlink($out); }
    }
    public function add_rank($in, $out)
    {   // writes $out = $in with taxonRank filled; returns the counts
        // 1st read: check every row, and collect the names that need a rank
        $fh = $this->open($in); $h = $this->read_header($fh);
        $names = array(); $line_no = 1; $bytes = 0;
        while(($line = gzgets($fh)) !== false) {
            $line_no++;
            if(($bytes += strlen($line)) > self::MAX_UNZIPPED) throw new \RuntimeException("The file is larger than 1 GB unzipped.");
            [$text] = self::split_eol($line);
            if($text === '') continue;
            $c = explode("\t", $text);
            if(count($c) > $h['n']) throw new \RuntimeException("Line " . number_format($line_no) . " has " . count($c) . " columns, but the header has " . $h['n'] . ". Please fix that line, then submit the file again.");
            if($h['rank'] !== null && trim($c[$h['rank']] ?? '') !== '') continue;
            $name = self::clean($c[$h['name']] ?? '');
            if($name !== '') $names[$name] = true;
        }
        gzclose($fh);
        $ranks = $this->ranks(array_map('strval', array_keys($names))); unset($names);

        // 2nd read: write the new file
        $r = array('rows' => 0, 'had_rank_column' => $h['rank'] !== null, 'has_taxonKey' => $h['key'] !== null, 'kept' => 0, 'short_rows' => 0,
                   'counts' => array(), 'lists' => array('' => array(), 'infraspecific name' => array())); // counts: rank => array(with taxonKey, without)
        foreach(array_merge(self::RANKS, array('')) as $k) $r['counts'][$k] = array('with' => 0, 'without' => 0);
        $tmp = $out . ".part"; $fh = $this->open($in); $w = fopen($tmp, 'wb');
        if(!$w) throw new \RuntimeException("The new file can't be written on the server.");
        try {
            $this->read_header($fh);
            $this->write($w, $h['text'] . ($h['rank'] === null ? "\t" . $h['new_header'] : '') . $h['eol']);
            while(($line = gzgets($fh)) !== false) {
                [$text, $eol] = self::split_eol($line);
                if($text === '') { $this->write($w, $line); continue; } // a blank line stays as it is
                $c = explode("\t", $text); $r['rows']++;
                if(count($c) < $h['n']) $r['short_rows']++;
                if($h['rank'] !== null && trim($c[$h['rank']] ?? '') !== '') { $r['kept']++; $this->write($w, $line); continue; }
                $name = $c[$h['name']] ?? '';
                $rank = $ranks[self::clean($name)] ?? '';
                $r['counts'][$rank][$h['key'] !== null && trim($c[$h['key']] ?? '') !== '' ? 'with' : 'without']++;
                if(isset($r['lists'][$rank]) && count($r['lists'][$rank]) < self::LIST_MAX) $r['lists'][$rank][] = $name;
                if($h['rank'] === null) $this->write($w, $text . str_repeat("\t", $h['n'] - count($c)) . "\t" . $rank . $eol); // a short row is padded, so the rank is in its column
                elseif($rank === '') $this->write($w, $line);
                else { $c = array_pad($c, $h['rank'] + 1, ''); $c[$h['rank']] = $rank; $this->write($w, implode("\t", $c) . $eol); }
            }
            gzclose($fh);
            if(!fclose($w) || !rename($tmp, $out)) throw new \RuntimeException("The new file can't be saved on the server.");
        }
        catch(\Throwable $e) { @unlink($tmp); throw $e; }
        return $r;
    }
    private function write($w, $s)
    {
        if(fwrite($w, $s) !== strlen($s)) throw new \RuntimeException("The new file can't be written completely: the server's disk may be full.");
    }
}
?>
