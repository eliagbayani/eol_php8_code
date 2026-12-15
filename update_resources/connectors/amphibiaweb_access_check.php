<?php
/* (Dec 15, 2026) Checks whether this server can reach AmphibiaWeb's XML service (amphib_ws) and species pages, or gets the "Please verify" check.
   Standalone: plain PHP + curl, no other files needed. Makes 2 requests per species, 2 seconds apart; changes nothing.
   Usage:
     php amphibiaweb_access_check.php                           // Acris crepitans, species 670
     php amphibiaweb_access_check.php Vitreorana parvula 1822   // genus, species, AmphibiaWeb species ID
*/
$genus   = $argv[1] ?? 'Acris';
$species = $argv[2] ?? 'crepitans';
$id      = $argv[3] ?? '670';

$xml_url  = "https://amphibiaweb.org/cgi/amphib_ws?where-genus=" . rawurlencode($genus) . "&where-species=" . rawurlencode($species) . "&src=eol";
$page_url = "https://amphibiaweb.org/species/" . rawurlencode($id);

function fetch($url)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
                                 CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'EOL-TraitBank-connector/1.0'));
    $body = curl_exec($ch);
    $info = array('http' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'final_url' => curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
                  'error' => curl_error($ch), 'bytes' => strlen((string) $body));
    curl_close($ch);
    $info['challenge'] = (stripos((string) $body, 'Please verify') !== false || stripos($info['final_url'], '/cgi/auth/challenge') !== false);
    return array((string) $body, $info);
}
function show($label, $url, $info)
{
    echo "\n== $label\n   URL:       $url\n   HTTP:      {$info['http']}" . ($info['error'] ? "  (curl error: {$info['error']})" : '') .
         "\n   Final URL: {$info['final_url']}\n   Bytes:     {$info['bytes']}\n   Result:    " .
         ($info['challenge'] ? "BLOCKED: got the \"Please verify\" check" : "not the check page") . "\n";
}

echo "Server: " . gethostname() . "   Time: " . date('Y-m-d H:i:s T') . "\n";

// 1. the XML service
list($xml, $info) = fetch($xml_url);
show("XML service (amphib_ws)", $xml_url, $info);
if (!$info['challenge'] && $xml !== '') {
    $edit_date   = preg_match('/<edit_date>\s*(.*?)\s*<\/edit_date>/is', $xml, $m) ? trim($m[1]) : '';
    $common_name = preg_match('/<common_name>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*<\/common_name>/is', $xml, $m) ? trim($m[1]) : '';
    $year = preg_match('/^(\d{4})/', $edit_date, $m) ? $m[1] : '';
    echo "   edit_date:   [$edit_date]  -> edit_year [$year]\n   common_name: [$common_name]\n";
    if ($year !== '' && $common_name !== '')
        echo "   CITATION:    AmphibiaWeb $year $genus $species: $common_name <https://amphibiaweb.org/species/$id> University of California, Berkeley, CA, USA. Accessed " . date('M j, Y') . ".\n";
    else echo "   No edit_date/common_name found. First 500 bytes:\n" . substr($xml, 0, 500) . "\n";
}

sleep(2); // polite

// 2. the species page (for comparison)
list($html, $info) = fetch($page_url);
show("Species page", $page_url, $info);
if (!$info['challenge'] && preg_match('/Species Account Citation\s*:?(.{0,400})/is', $html, $m))
    echo "   Page citation: " . trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) . "\n";

echo "\nDone. Nothing was changed.\n";
