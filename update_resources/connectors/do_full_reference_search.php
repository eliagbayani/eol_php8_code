<?php
namespace php_active_record;
/* Finds the DOI of references that have only a full_reference text (no DOI or other identifier), using CrossRef's REST API
   (the same free-text matching as https://apps.crossref.org/SimpleTextQuery). Library: lib/connectors/FullReferenceSearchAPI.php
start Nov 14, 2026:
php do_full_reference_search.php _ '{"task": "search_DOIs_for_full_references", "file": "/path/reference.tab", "limit": 200}'   //test: the first 200 rows
php do_full_reference_search.php _ '{"task": "search_DOIs_for_full_references", "file": "/path/reference.tab"}'                 //all rows
php do_full_reference_search.php _ '{"task": "search_DOIs_for_full_references", "file": "/path/reference.tab", "start": 1001}'   //from data row 1001 on
    - "file": a TSV whose header has 'identifier' and 'full_reference' (other columns are ignored). Path as the container sees it.
    - Report: Reference_maintenance/<file name>_DOIs_<YYYYmmdd_HHMMSS>.tsv, written row by row:
      identifier, full_reference, searched_text (what was sent to CrossRef: without quotes a spreadsheet put around it, a FishBase "(Ref. N)" at the end or a stray "0" after the authors),
      text_changes (what that pre-processing changed in the row, in plain words; empty = nothing; the guide counts each kind), status, DOI, DOI_URL (the DOI as a https://doi.org/ link), DOI_source (CrossRef, DataCite or citation), review_note, parsed_* (what was read from the citation), crossref_* (the candidate), checks
      plus <same name>_guide.txt: the results and how to review them, for the Data Managers.
      Only the newest 50 reports (with their guides) are kept (20 until Nov 26, 2026); older ones are deleted when a search starts.
    - status: matched (journal, volume, year and page agree) / possible (all but the page agree: look at it) / not found / skipped / error (run again)
      DOI is filled only for matched and possible; review_note says what was found, in plain words.
    - Citation styles read: TraitBank's, FishBase's, "Author AB (Year) Title. Journal Vol: pages", APA, Harvard, Chicago, MLA (Vancouver: no volume or pages),
      "A. B. Author;C. Author. Year. Title. pp. 43-50. Journal. vol. 44" and "... Journal. vol. 46. pp. 233 - 240" (Nov 19, 2026).
      Also (Dec 2, 2026) a slash for the colon before ",YEAR" at the end, e.g. "Phytologia,70(1)/47,1991." (Brazilian Flora: 360 more DOIs, 258 matched, 102 possible).
    - Nov 19, 2026 (from the Data Managers' DOI list): CrossRef's journal is also found at the end of a title left in front of it; a CrossRef record
      without a volume (e.g. JSTOR's "Mammalian Species") can be 'possible' when the first author agrees; and a citation with a typo in its
      journal/volume/issue/page (or the journal's old name) can be 'possible' when the year, first author and 90% of the title agree.
    - Nov 19, 2026, quality round (checked on the Data Managers' list and on 540 other citations; no wrong DOI added): more number styles
      (article numbers, "Volume 9, Issue 2, Pages ...", the year as the volume when CrossRef agrees); renamed journals (RENAMED_JOURNALS);
      datasets cited as datasets are looked up in DataCite first; never a table of contents, a preprint for a published article, or a
      figure/Plazi copy; Mammalian Species numbers must agree; a citation without a year is 'matched' only if author and title agree too.
    - How reliable it is (Nov 19, 2026): tested on 3,561 citations whose DOIs the Data Managers already knew, the Google Sheet
      "doi match tests" (Sheet1): https://docs.google.com/spreadsheets/d/1dtNG5qNIT_Y7E2JlR8QCboC1YWn6IwabMV9TQ2fJL4w/edit?gid=0
      Every 'matched' DOI was correct (2,682), and 560 of 561 'possible' ones; 318 'not found'. It's strict on purpose: when it
      isn't sure, it gives no DOI rather than a wrong one. See "CHECKED AGAINST THE DATA MANAGERS' DOIs" in
      FullReferenceSearchAPI.php; the test cases 'dm-sheet-<identifier>' are rows of that sheet.
    - A 'not found' row whose closest CrossRef candidate (crossref_DOI) scored 80 or more (HINT_SCORE) says "Worth a look" in its review_note
      (about 9 in 10 were right on that sheet); the DOI column stays empty, as CrossRef's candidates alone also give wrong DOIs.
      A DOI written in the citation (e.g. "doi:10.1594/PANGAEA.692046") is checked in CrossRef instead of searching.
    - Author and title checks (on by default): the first author's surname and CrossRef's title words also count; they break ties, and a
      'matched' row whose authors clearly differ becomes 'possible'. A citation with no volume or pages (a book, or Vancouver style) can be
      'possible' when the first author and 90% of CrossRef's title agree. To turn them off for a run: add "author_title_checks": false, e.g.
      php do_full_reference_search.php _ '{"task": "search_DOIs_for_full_references", "file": "/path/reference.tab", "author_title_checks": false}'
      (to turn them off for good, or remove them: see AUTHOR_TITLE_CHECKS in FullReferenceSearchAPI.php)
    - DataCite, a second search (on by default, with the author and title checks): rows CrossRef can't confirm and with no volume or pages
      (datasets, reports, theses, books) are also searched in DataCite, e.g. PANGAEA and GBIF datasets; at most 'possible'.
      To turn it off for a run: add "datacite_search": false (for good, or to remove it: see DATACITE_SEARCH in FullReferenceSearchAPI.php)
    - Year limit (Nov 25, 2026), off by default: add "min_year": 1900 to skip rows published before 1900, e.g.
      php do_full_reference_search.php _ '{"task": "search_DOIs_for_full_references", "file": "/path/reference.tab", "min_year": 1900}'
      They are in the report as 'skipped' (review_note: "Published in 1823, before 1900 ..."), so the report still has every row; the estimate
      and the guide count them. CrossRef has almost no DOIs for works that old (Brazilian Flora: 1 in 443 sampled citations before 1900), so
      this saves hours on old floras. A row with no year is still searched, and a citation that gives its own DOI is still checked.
    - Second search without the year (Nov 25, 2026), on by default: a row still 'not found' that has a year, a first author, a page and a title is
      searched once more without the year limit, for citations with a wrong year (e.g. "Dunn 1954 ... Copeia, 1954, 135-136" is Copeia no. 154 of 1926).
      Given only as 'possible', and only when CrossRef's first author, 90% of the title, the journal and the page all agree (never a book or preprint);
      checks say "search=without the year". To turn it off for a run: add "other_year_search": false. See other_year_route() in FullReferenceSearchAPI.php.
    - Tests: the known cases (problems fixed before, CrossRef's own sample citations, citation styles) must still give their expected results:
      php do_full_reference_search.php _ '{"task": "run_tests"}'
      The cases are in lib/connectors/FullReferenceSearchAPI_tests.json: add one whenever a problem is fixed. Also [Run Tests] on the web page.
    - Changes nothing else. CrossRef answers are cached (never expire), so a re-run or a resumed run is instant for rows already searched.
    - CROSSREF_MAILTO in config/environments/<env>.php (not in GitHub): our contact email, sent with every call as CrossRef asks ("polite pool").
    - Polite: one call at a time, a 1-second pause after each (about 3 seconds per new reference); faster paces (1.0-1.7 s between calls)
      got HTTP 429 (Nov 21, 2026). On HTTP 429 (too many requests) or
      503 (busy) it waits (CrossRef's Retry-After, else 1, 2, 4, 8 minutes); after 5 in a row it stops cleanly and prints the "start" to resume with.
    - What it says (Nov 21, 2026; the user should never have to guess what is happening):
      - a file it can't find or read: an ERROR at once, before any wait (inside Docker only /Volumes/..., /var/www/html/... and /extra/... exist,
        not /Users/... or ~/Desktop); exit code 1, so a Jenkins build fails
      - one search at a time, also across the web and Jenkins containers: if another one runs, "WAITING: another search is running: [file],
        started ..., in ..." and a line every 10 minutes, then "this one starts now"
      - before the first CrossRef call: the estimate (rows new / searched before, time); then a progress line every 50 rows
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
// /* during development
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
$GLOBALS['ENV_DEBUG'] = true; //set to true during development
// */
ini_set('memory_limit','2048M');
$timestart = time_elapsed();
$params['jenkins_or_cron'] = @$argv[1]; //not needed here
$param                     = json_decode((string)@$argv[2], true);
if(!is_array($param) || empty($param['task'])) {
    // (Nov 25, 2026) say why: e.g. a Jenkins line commented out with "###" inside the JSON (JSON has no comments), or a missing comma
    $why = !is_array($param) ? "it isn't valid JSON (" . json_last_error_msg() . ")" : "it has no \"task\"";
    echo "\nERROR: the parameters can't be used: $why. Nothing was searched. Got: [" . @$argv[2] . "]";
    if(!is_array($param) && preg_match('/^\s*(#|\/\/)/m', (string) @$argv[2])) echo "\nA line starts with # or //: JSON has no comments. Delete that line, or move it outside the quotes (in Jenkins, below the command).";
    echo "\nPut the JSON in single quotes, e.g. php do_full_reference_search.php _ '{\"task\": \"search_DOIs_for_full_references\", \"file\": \"...\"}'\n";
    exit(1);
}

require_library('connectors/ZenodoTraitBankAPI');
require_library('connectors/GenerateTB_Files_Functions');
require_library('connectors/FullReferenceSearchAPI');
$func = new FullReferenceSearchAPI($param);
$result = $func->start();
if($result === false || $result === null) { // an ERROR line above says why; exit code 1, so Jenkins marks the build as failed instead of successful
    echo "\nThe run ended with an error (see the ERROR line above). Nothing more was done.\n";
    exit(1);
}
?>
