<?php
namespace php_active_record;
/* connector: [called from DwCA_Utility.php, which is called from analyze_MoF.php]
e.g. php update_resources/connectors/analyze_MoF.php _ '{"resource_id": "AmphibiaWeb_finale"}'
     reads:  resources/AmphibiaWeb_finale.tar.gz
     writes: resources/AmphibiaWeb_finale_analyzed.tar.gz

What it does:
Reads a DwCA and writes a new one in which the MeasurementOrFact (MoF), Association and Occurrence records are checked against
the EOL terms list. Records that can't be supported by the terms list are dropped; URIs in qualifier fields that aren't in the terms list are blanked.
DwCA_Utility copies all other extensions (taxon, media, reference, agent, vernacular, etc.) as-is.

Terms list (the authority on terms):
  applications/content_server/resources/TB_files/22776577_Terms/input_files/terms_1.0.tsv
  loaded via ConvertNewModel_2DwCA::generate_measurements_values_associations(), which returns its 4 term types:
  measurement, value, association, metadata. The filename may change in later versions (e.g. terms_1.1.tsv).

Principle: include as many records as possible; drop only what can't be supported, i.e. the record with the unknown term,
plus only what depends on it. One bad record never drops a sibling record.
  - A trait whose own measurementType and measurementValue are valid is always included, even when some of its context or
    qualifiers are dropped or blanked: "femur = 1590 mm" is included when "adult female" can't be supported.
  - A lone "60" is included when its measurementUnit URI is unknown: the unit is blanked and reported.

A MoF row has an unknown term if:
  - measurementValue is a URI not in EOL values, or
  - trait row (measurementOfTaxon = true): measurementType is not an EOL measurement term, or
  - context or child row (measurementOfTaxon not true): measurementType is not an EOL measurement or metadata term
    (e.g. sex, lifeStage, sample size, locality, contributor are metadata terms).
  A measurementType that is in the terms list only as a value term is misused rather than undefined. The row is still dropped,
  and reported separately. Examples: WoRMS's brooding (CEPH_0000036) and asexual reproduction (GO_0019954) traits;
  natdb4's "mean annual temperature" context rows. Such terms are not remapped and not added to the terms list (decided 2026-11-18).
An association has an unknown term if associationType is a URI not in EOL associations.

Rules:
  1. Trait row (has occurrenceID, measurementOfTaxon = true) with an unknown term
     => only this row is dropped, with its child rows. Other MoF and associations of the occurrence are included.
  2. Context row (has occurrenceID, measurementOfTaxon not true; e.g. sex, lifestage, sample size) with an unknown term
     => only this context row is dropped, with its child rows. The traits of the occurrence are included.
  3. Child row (no occurrenceID; linked to its parent by parentMeasurementID) with an unknown term
     => only this child row is dropped, with its own child rows. Its parent and occurrence are included,
        even if the child qualified the parent.
  4. Association with an unknown associationType
     => only this association is dropped. MoF and other associations are included.
     (Dec 19, 2026) Except for the datasets in KEEP_UNDEFINED_ATYPE (GloBI): the association is kept, with its occurrences, and reported
     in the warning-rows report and its summary instead ("...; kept, not deleted (rule for this dataset: GloBI)").
  5. Any row whose parent/ancestor measurement is dropped is dropped too.
  6. Every orphaned occurrence is dropped: one that no included MoF row and no included association uses (as occurrenceID or
     targetOccurrenceID). This covers occurrences that lost all their records here, and occurrences that were already
     orphaned in the source; the run log counts the two separately.
  7. Qualifier fields: a URI value not in the terms list is blanked, and the record is included. Plain-text (non-URI) values are
     left as-is. Only included records are looked at.
     (Dec 14, 2026) A URI that is in the terms list, but not as a `value` term (e.g. bodyPart UBERON_0001017, "central nervous system",
     a `metadata` term), is kept, not blanked, and listed in the warning-rows report: "bodyPart [URI] ([name]) is in the terms list as
     metadata, not value, but it was kept". Before, it was blanked like an unknown URI.
       MoF:         measurementUnit, statisticalMethod, sex, lifeStage, bodyPart, measurementDeterminedBy
       Association: measurementDeterminedBy
       Occurrence:  sex, lifeStage, reproductiveCondition, establishmentMeans, physiologicalState, bodyPart
     Occurrence basisOfRecord and behavior are left as-is (no archive had values in them as of 2026-11-18).
  7b. (Dec 21, 2026) Columns named by a term URI: a column of the MoF, occurrence or association table whose term isn't a Darwin Core,
     Dublin Core, Audubon Core, GBIF or EOL schema field (SCHEMA_NAMESPACES), e.g. the Data Managers' https://www.wikidata.org/entity/Q1759450
     (Algae, Body Size, Botany Literature) and http://purl.obolibrary.org/obo/UBERON_0000061 (Botany Literature). Rule 7 didn't look at them.
     A URI value in such a column that is not a `value` term is kept (not blanked: the columns are the Data Managers' own) and listed in the
     warning-rows report, with the reason: "[field] [URI] ([name]) is in the terms list as [type], not value, but it was kept (column [URI])",
     or "[field] [URI] is not in the terms list, but it was kept (column [URI])". E.g. Botany Literature: Q1759450 Q3770571 ("polyphenism",
     a measurement term) on 231 rows. Plain-text values are left as-is, as in rule 7. The run log and the debug report also say, for each such
     column with values, whether the column's own URI is in the terms list (Q1759450 and UBERON_0000061 aren't, as of Dec 21, 2026).
  8. A MoF row whose occurrenceID is not in the occurrence table is dropped, with its child rows (rule 5).
     Not applied if the archive has no occurrence table.
  9. (Dec 14, 2026) referenceID: an ID that has no citation, i.e. no row in the DwCA's reference table and not in the master sources.tsv,
     is removed from the row's referenceID; the row is kept, with its other referenceIDs. E.g. FishBase: 11 such IDs in 13 MoF rows
     ("FishBase_11c4628c...;04c84b46..." -> "FishBase_11c4628c..."). This is a data problem in the source DwCA (it uses an ID it has no
     citation for), and the reports say so: each removal is a line in the warning-rows report, "removed referenceID [ID]: a data problem in
     the source DwCA, which uses this ID but has no citation for it (...)". MoF, association and occurrence rows. Not applied if the archive has no
     reference table (every ID would look dead). The source column is not touched.

References (Nov 20, 2026): each reference's identifier is replaced by its DOI as a link (DOI_URL, e.g. https://doi.org/10.1093/jn/44.1.43),
found by Full Reference Search (FullReferenceSearchAPI::find_DOI(), the same code and the same CrossRef/DataCite cache as the tool).
  - Taxon's referenceID column is removed (Nov 29, 2026), first, in every pass: taxa's references are not searched (below), and a reference
    used only by taxa is then unused, so it is trimmed from reference.tab. The run log and debug report give the number of taxa that had one.
  - Only the references the MoF, associations or occurrences use are searched (Nov 26, 2026; occurrences added Nov 29, 2026):
    those whose identifier is in a referenceID (several joined by ';' or '|') of a kept MoF or Association row or a kept occurrence (rule 6).
    A reference used only by another table (e.g. media) or only as a source keeps its identifier ('not searched (not used as referenceID by the MoF, associations or occurrences)').
  - reference.tab is trimmed first (Nov 26, 2026): only the rows whose identifier is used as a referenceID or source in the MoF
    (measurement_or_fact[_specific].tab), Association, Taxon or Occurrence (occurrence[_specific].tab) are kept; the others are removed
    (not searched, not written). Nov 27, 2026: checked against the rows that are written: the kept MoF and association rows (rules 1-4, 8),
    the occurrences they keep (rule 6), every taxon (its source; Nov 29, 2026: no longer its referenceID), and every row of the other extensions (e.g. media). So no reference a written row uses
    is removed, and no orphan is left: the run log and debug report say "reference.tab: N rows written, orphans (used by no written row): 0".
  - A reference whose identifier is already in the master sources.tsv is kept exactly as it is (Nov 30, 2026): not searched, not prefixed with
    supplied_name, so it still matches the master. E.g. a new-model TB dataset (Jenkins "03 Generate TB Files"), whose references all come from the
    master. A legacy DwCA's own identifiers (hashes) aren't in the master, so they are handled as below. See load_master_ids().
  - Only 'matched' and 'possible' DOIs are used; 'not found', 'skipped' and 'error' references keep their identifier.
  - Every referenceID (MoF, Association, Occurrence; several IDs joined by ';' too) is changed the same way, so no link breaks.
  - A ';' in a DOI (old SICI DOIs, e.g. 10.1656/1528-7092(2003)002[0159:ANSOEC]2.0.CO;2) is written as %3B, since ';' separates referenceIDs;
    https://doi.org/...2.0.CO%3B2 opens the same page.
  - Two references with the same DOI are merged: one row is kept, and every ID points to it (Nov 22, 2026: the better one, not just the first):
      1. 'matched' over 'possible'
      2. then the one more of whose parts agree with CrossRef's record (journal, volume, issue, year, page, author, title)
      3. then the one with more parts read from it (author, year, journal, volume, issue, page): the more complete citation
      4. then the one that needed fewer clean-ups before the search (e.g. %...% markup, HTML): the cleaner text
      5. then the longer full_reference; and last, the first one in the file
    Each merge is listed in the debug report: the reference kept and the ones dropped, with their status and counts.
  - Options for the search (Nov 25, 2026), from analyze_MoF.php's JSON, as in do_full_reference_search.php: "min_year" (e.g. 1900: references
    published before it are 'skipped', not searched, and keep their identifier) "datacite_search" (false: CrossRef only) and "other_year_search" (false: no second search without the year, Dec 4, 2026). Without them:
    no year limit and DataCite on. Use the same options as the resource's Full Reference Search run, so the lookups come from the cache.
    They are said in the run log and the debug report.
  - Always on. A new full_reference costs about 3 seconds (CrossRef's polite pace); cached ones are instant, so a re-run is fast.
    If CrossRef keeps answering HTTP 429/503, the lookups stop for this run and the remaining references keep their identifiers.
  - Every reference with its result: resources/neo4j_analyzed/[resource_id]_references_DOI_[date].tsv
    (old_identifier, status, DOI_URL, new_identifier, full_reference).
  - Also Full Reference Search's own report and guide, as the tool writes them, in CONTENT_RESOURCE_LOCAL_PATH/Reference_maintenance/:
    [resource_id]_reference_DOIs_[YYYYmmdd_HHMMSS].tsv + _guide.txt (counted with the tool's reports: only the newest 50 are kept).
  - Reference and Taxon are written here (not copied by DwCA_Utility), since both can have referenceIDs.
  - Last step (Nov 27, 2026), with "supplied_name" (e.g. "AmphibiaW") in analyze_MoF.php's JSON: every kept reference without a DOI gets it as a
    prefix, e.g. e08f2f16ad18c5858f490e8ec7778dc3 -> AmphibiaW_e08f2f16ad18c5858f490e8ec7778dc3 (new_ref_id()), and so does every referenceID
    (and a source that is a reference identifier) using it. Without "supplied_name", the identifiers are kept as they are.
  - Tables analyze_MoF.php leaves out of the output (media, agent, vernacular) don't count as using a reference (Nov 27, 2026).

(Dec 7, 2026) neo4j_analyzed/ (all the reports below) is in the dataset's own folder, no longer one shared resources/neo4j_analyzed/ (analyzed_folder()):
  TB_dwca: TB_files/[base]_TraitBank/neo4j_analyzed/, e.g. TB_files/23072529_Algae_TraitBank/neo4j_analyzed/;
  legacy_dwca: TB_files_from_DwCA/[name]_TraitBank/neo4j_analyzed/, e.g. TB_files_from_DwCA/WoRMS_TraitBank/neo4j_analyzed/.
  generate_TB_files and the legacy convert keep it when they rebuild that folder; it is not in the TraitBank .zip.
Report: resources/neo4j_analyzed/[resource_id]_analyzed_debug_[date].txt, with these sections (only those that occur):
  Undefined mValue                                    - value URIs not in the terms list (rules 1-3). (Dec 6, 2026) a value URI that is a
                                                        `measurement` term is no longer deleted: the row is kept, with a warning (see below)
  Undefined mType                                     - trait types not in the terms list (rule 1)
  Undefined mType of a context/child row              - (rules 2-3)
  (Dec 7, 2026) A value term as mType ("mType is an EOL value term, not a measurement term"; "mType of a context/child row is an EOL value term,
  not a measurement or metadata term") is no longer deleted: the row is kept, with a warning (see below)
  Undefined aType                                     - association types not in the terms list as association terms (rule 4). (Dec 18, 2026) in the
                                                        deleted-rows report, each reason says why: "(not in the terms list)" or "(in the terms list as a
                                                        measurement term, not as an association term)"; so do Undefined mType and mValue
  Orphaned occurrences in the source (deleted)        - count (rule 6)
  Blanked [extension].[field] (URI not in the terms list) - each blanked URI with its number of records (rule 7)
  Kept [extension].[field] (in the terms list, but not as a value term) - (Dec 14, 2026) each such URI, its type(s) and number of records (rule 7)
  Column [extension].[field], named by a term URI: [URI] (in the terms list as ... / not in the terms list) - (Dec 21, 2026) rule 7b: its records
                                                        with a value, and each URI value that is not a value term (kept), with its type and records
  MoF rows pointing to a missing occurrence (deleted) - rows and distinct occurrenceIDs (rule 8)
  Removed referenceID: data problem in the source DwCA (the ID is used, but the source has no citation for it)
                                                      - (Dec 14, 2026) each ID removed by rule 9, with its number of rows
  References: identifier replaced by DOI_URL          - counts by Full Reference Search status, merged rows
  Rows deleted (MoF and associations), by reason      - (Nov 30, 2026) each reason with its number of rows, and the total
  Reports of this run (tables in neo4j_analyzed/)     - (Dec 21, 2026) each .tsv report this run wrote, with its number of rows: the deleted rows,
                                                        the rows kept with a warning, and their summaries. The .tsv reports are plain tables (no
                                                        "# Run:" lines since Dec 21, 2026): this report's first lines say when the run was.
  (Nov 30, 2026) The Undefined/EOL value term sections give each term with the number of rows it deleted, e.g. "...Ash_content  (rows: 121)".
Every deleted row (Nov 30, 2026): resources/neo4j_analyzed/[resource_id]_analyzed_deleted_rows_[date].tsv (Dec 21, 2026: a plain table, its column row first; from Dec 10, 2026 it started with "# Run:" and "# Result:" lines; no row = no file, since Dec 14, 2026): table, measurementID or
  associationID, occurrenceID, measurementType or associationType, measurementValue or targetOccurrenceID, parentMeasurementID, reason.
  (Dec 8, 2026) Each run first removes the resource's earlier deleted_rows and warning_rows files (any date), so none is left out of date.
  Rows deleted because their parent was deleted have the reason "its parent or ancestor measurement was deleted".
  (Dec 18, 2026) And its summary: resources/neo4j_analyzed/[resource_id]_analyzed_deleted_rows_summary_[date].tsv, one row per distinct
  measurementType (MoF) or associationType (association) and reason: table, the type, its name and type(s) in the terms list, reason, rows;
  most rows first. (Jan 2, 2027) Also the term the reason is about (e.g. an undefined measurementValue), with its name and type(s) in the terms
  list ("not in the terms list"), in 3 columns before rows; columns 3-4 are headed "the type's name in the terms list", "the type in the terms list as". Not written when no row is deleted (and its older dated files are deleted). See write_rows_summary().
  (Dec 19, 2026) The warning-rows report gets one too, the same way: [resource_id]_analyzed_warning_rows_summary_[date].tsv (warning, not reason).
Every row kept with a warning (Dec 6, 2026): resources/neo4j_analyzed/[resource_id]_analyzed_warning_rows_[date].tsv (every run, like the deleted rows), same columns
  with "warning" instead of "reason". Today: a measurementValue that is a `measurement` term in the terms list, not a `value` term; and
  (Dec 5, 2026, associations spec E) a measurementType that is an `association` term with a `value` term in measurementValue, e.g. "have host: vertebrates":
  kept as a regular trait. With an empty or non-value measurementValue it is deleted ("mType is an EOL association term, but measurementValue is not a value term").
  (Dec 7, 2026) a measurementType that is a `value` term, on a trait row or a context/child row (e.g. Body Type's https://www.wikidata.org/entity/Q13415392).
  (Dec 11, 2026) Every value blanked by rule 7, one line per value: table MoF, association or occurrence, the row's IDs, and the warning
  "blanked [field] (URI not in the terms list): [URI]". The row itself is kept. (Dec 14, 2026) A URI in the terms list as another type
  is kept, one line per value: "[field] [URI] ([name]) is in the terms list as [type], not value, but it was kept". For an occurrence, the measurementID column has the measurementIDs of its MoF rows. Columns named like the deleted rows', since association and occurrence rows are in it too.
  Debug report section: "Rows kept with a warning (MoF, plus blanked values), by warning" (the blanked ones counted by field).

Passes:
  Pass 0 ('collect_occ') - reads the occurrenceIDs of the occurrence table (for rule 8).
  Pass 1 ('collect') - applies rules 1-4 and 8 to MoF and Association: fills del_mID, flag_oID and child_parent.
  Then the references (Nov 27, 2026: after pass 1, so only the rows that will be written count):
    'collect_used_refs' - the identifiers used as referenceID or source by the rows that will be written, in every table (mof_kept(),
      assoc_kept()); the references not in it are removed from reference.tab.
    'collect_mof_refs' - the referenceIDs of the kept MoF and association rows, and the kept occurrences: only these get a DOI lookup (not the taxa).
    'collect_ref' - looks up the DOI of each of those references (Full Reference Search): fills ref_map (old identifier => DOI_URL).
  Pass 2 ('write') - writes Reference and Taxon (with the new identifiers), then MoF, Association, Occurrence, applying rules 1-8. While writing MoF and Association it
    records every occurrenceID that an included record uses (used_oID), so that Occurrence can apply rule 6.
  Run it in the Jenkins container (12g); the web container (1g) runs out of memory on large resources like WoRMS.
*/
use \AllowDynamicProperties; //for PHP 8.2
#[AllowDynamicProperties] //for PHP 8.2
class AnalyzeMoF_API
{
    // (Dec 10, 2026) the column rows of the two row reports (each report's first line; Dec 14, 2026: no file when it has no row, see write_row_report_headers())
    const DELETED_ROWS_COLUMNS = array('table', 'measurementID or associationID', 'occurrenceID', 'measurementType or associationType', 'measurementValue or targetOccurrenceID', 'parentMeasurementID', 'reason');
    // (Dec 11, 2026) the warning-rows report also lists every blanked value (MoF, association and occurrence rows), so the columns name both kinds of row, like DELETED_ROWS_COLUMNS
    const WARNING_ROWS_COLUMNS = array('table', 'measurementID or associationID', 'occurrenceID', 'measurementType or associationType', 'measurementValue or targetOccurrenceID', 'parentMeasurementID', 'warning');
    const REFERENCES_DOI_COLUMNS = array('old_identifier', 'status', 'DOI_URL', 'new_identifier', 'full_reference');
    // (Dec 18, 2026) the deleted-rows summary, see write_rows_summary(); (Dec 19, 2026) and the warning-rows summary
    // (Jan 2, 2027) clearer: columns 3-4 say they are about the type (column 2), and the term the reason or warning is about gets its own 3 columns
    // (Brazilian Flora: type RO_0002303 "habitat" is in the list; the term missing is the value ENVO_00002031, which was only inside the reason)
    const DELETED_SUMMARY_COLUMNS = array('table', 'measurementType or associationType', "the type's name in the terms list", 'the type in the terms list as', 'reason',
        'term the reason is about', "that term's name in the terms list", 'that term in the terms list as', 'rows');
    const WARNING_SUMMARY_COLUMNS = array('table', 'measurementType or associationType', "the type's name in the terms list", 'the type in the terms list as', 'warning',
        'term the warning is about', "that term's name in the terms list", 'that term in the terms list as', 'rows');
    // (Dec 19, 2026) rule 4 exception: the datasets (base resource_id => name) whose associations with an undefined associationType are kept, not
    // deleted, and reported in the warning-rows report and its summary. GloBI: its 595 such rows (Dec 18, 2026) are kept for the DMs to recode.
    const KEEP_UNDEFINED_ATYPE = array('globi_assoc' => 'GloBI');
    const KEPT_ATYPE_KEY = 'Undefined aType, rows kept (rule for this dataset)'; // its debug-report section
    // (Dec 21, 2026) rule 7b: a column of the MoF, occurrence or association table whose term is not under one of these is a column named by a
    // term URI, e.g. the Data Managers' https://www.wikidata.org/entity/Q1759450 and http://purl.obolibrary.org/obo/UBERON_0000061 (see term_named_columns())
    const SCHEMA_NAMESPACES = array('http://rs.tdwg.org/dwc/terms/', 'http://rs.tdwg.org/ac/terms/', 'http://purl.org/dc/terms/', 'http://purl.org/dc/elements/1.1/',
                                    'http://eol.org/schema/', 'http://rs.gbif.org/terms/');

    function __construct($archive_builder, $resource_id, $archive_path, $frs_options = array(), $options = array())
    {
        $this->resource_id = $resource_id;
        // (Nov 27, 2026) from analyze_MoF.php: "supplied_name" (e.g. "AmphibiaW": prefix for the identifiers of the references without a DOI)
        // and the rowtypes analyze_MoF.php leaves out of the output (media, agent, vernacular): their rows don't count as using a reference
        $this->supplied_name = trim((string) @$options['supplied_name']);
        $this->discarded_rowtypes = (array) @$options['discarded_rowtypes'];
        $this->ref_prefixed = 0;
        $this->frs_options = (array) $frs_options; // Full Reference Search options: "min_year", "datacite_search" (Nov 25, 2026), "other_year_search" (Dec 4, 2026)
        $this->archive_builder = $archive_builder;
        $this->archive_path = $archive_path;
        $this->download_options = array('cache' => 1, 'resource_id' => $resource_id, 'expire_seconds' => 60*60*24*1, 'download_wait_time' => 500000, 'timeout' => 10800, 'download_attempts' => 1, 'delay_in_minutes' => 1);
        $this->debug = array();
        // (Dec 7, 2026) the reports go to the dataset's own folder (was CONTENT_RESOURCE_LOCAL_PATH/neo4j_analyzed for all), see analyzed_folder()
        $temp = self::analyzed_folder($resource_id); if(!is_dir($temp)) mkdir($temp, 0775, true);
        $this->neo4j_analyzed_folder = $temp;
        echo "\nneo4j_analyzed folder: [$temp]\n";
        $this->modulo = 20000; // progress echo every [modulo] rows; a table of a million rows or more uses 100,000 (see progress_modulo())
        $this->keep_undefined_aType = (string) @self::KEEP_UNDEFINED_ATYPE[self::resource_base($resource_id)]; // (Dec 19, 2026) e.g. 'GloBI', or ''
        if($this->keep_undefined_aType !== '') echo "\nRule 4 exception ({$this->keep_undefined_aType}): associations with an undefined associationType are kept, and reported as warnings\n";
    }
    public static function resource_base($resource_id)
    {   // (Dec 19, 2026) e.g. globi_assoc-with-hC_neo4j_1_eolID_analyzed -> globi_assoc; 23072529_Algae_finale -> 23072529_Algae (as analyzed_folder())
        $base = preg_replace('/_analyzed$/', '', (string) $resource_id);
        foreach(array('/_finale$/', '/-with-hC_neo4j_1_eolID$/', '/_taxaFixed$/') as $re) $base = preg_replace($re, '', $base);
        return $base;
    }
    // (Dec 7, 2026) legacy DwCAs whose Jenkins TARGET (and so the convert's TB_files_from_DwCA/{name}_TraitBank folder) is not the resource_id's base name
    const LEGACY_FOLDER_NAMES = array('globi_assoc' => 'GloBI', 'fishbase' => 'FishBase', 'wikipedia_en_traits' => 'Wikipedia', 'TreatmentBank_final' => 'TreatmentBank',
        'AnAge2' => 'AnAge', '1736875776' => 'FungiEcomorphological', '20_ENV_final' => 'ZooKeys', '792_ENV' => 'DeutscheEntZeitschrift',
        '798_ENV' => 'NotaLepidopterologica', '834_ENV' => 'ZoosystematicsAndEvolution');
    public static function analyzed_folder($resource_id)
    {   // (Dec 7, 2026) the dataset's own neo4j_analyzed/ folder, from the resource_id (with or without "_analyzed"):
        //   TB_dwca:     23072529_Algae_finale               -> TB_files/23072529_Algae_TraitBank/neo4j_analyzed
        //                (when TB_files/23072529_Algae_TraitBank/ or TB_files/23072529_Algae/ exists)
        //   legacy_dwca: WoRMS-with-hC_neo4j_1_eolID         -> TB_files_from_DwCA/WoRMS_TraitBank/neo4j_analyzed
        //                globi_assoc-with-hC_neo4j_1_eolID   -> TB_files_from_DwCA/GloBI_TraitBank/neo4j_analyzed (LEGACY_FOLDER_NAMES)
        $root = rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/');
        $base = self::resource_base($resource_id);
        if(is_dir("$root/TB_files/{$base}_TraitBank") || is_dir("$root/TB_files/$base")) return "$root/TB_files/{$base}_TraitBank/neo4j_analyzed";
        $name = @self::LEGACY_FOLDER_NAMES[$base] ?: $base;
        return "$root/TB_files_from_DwCA/{$name}_TraitBank/neo4j_analyzed";
    }
    /*================================================================= STARTS HERE ======================================================================*/
    private function initial()
    {
        require_library('connectors/ZenodoTraitBankAPI');
        require_library('connectors/ConvertNewModel_2DwCA');
        $func = new ConvertNewModel_2DwCA(false, array());
        $ret = $func->generate_measurements_values_associations();
        $this->eol_term_values = $ret['values']; $this->eol_term_measurements = $ret['measurements']; $this->eol_term_associations = $ret['associations'];
        $this->eol_term_metadata = @$ret['metadata'] ?: array();
        $this->eol_term_names = @$ret['names'] ?: array(); // (Dec 14, 2026) rule 7: a URI in the terms list under any type is kept
        if(!$this->eol_term_metadata) exit("\nERROR: no metadata terms loaded; context and child MoF rows can't be checked. Will terminate.\n");
        echo "\neol_term_values: [".count($this->eol_term_values)."]";
        echo "\neol_term_metadata: [".count($this->eol_term_metadata)."]";
        echo "\neol_term_measurements: [".count($this->eol_term_measurements)."]";
        echo "\neol_term_associations: [".count($this->eol_term_associations)."]";
        // print_r($this->eol_term_values); print_r($this->eol_term_measurements); print_r($this->eol_term_associations); exit("\nstopx 3\n");
    }
    function start($info)
    {   
        self::initial();
        // /* Read the DwCA in question:
        $tables = $info['harvester']->tables; // print_r($tables); exit;
        $extensions = array_keys($tables); print_r($extensions); //exit;

        // --------------------- 1st pass: find the records with undefined terms (see rules at the top of this file)
        $this->del_mID = array();       // measurementIDs to delete (their descendants are deleted too)
        $this->problem_rows = array(); $this->deleted_fh = null; $this->deleted_file = ''; $this->deleted_counts = array(); // (Nov 30, 2026) deleted-rows report
        $this->warning_fh = null; $this->warning_file = ''; $this->warning_counts = array(); // (Dec 6, 2026) rows kept with a warning
        self::remove_old_row_reports(); // (Dec 8, 2026) so a run that deletes nothing (or warns of nothing) leaves no out-of-date file behind
        $this->flag_oID = array();      // occurrenceIDs that lost a record; deleted in 2nd pass only if no kept MoF or kept association uses them
        $this->used_oID = array();      // occurrenceIDs used by a kept MoF or kept association (filled in 2nd pass); all others are orphans
        $this->orphans = array('lost all its records' => 0, 'already orphaned in the source' => 0);
        // Rule 7: qualifier fields whose URI value must be in EOL values, else the value is blanked (record kept)
        $this->blank_fields = array(
            'mof'         => array('measurementUnit', 'statisticalMethod', 'sex', 'lifeStage', 'bodyPart', 'measurementDeterminedBy'),
            'association' => array('measurementDeterminedBy'),
            'occurrence'  => array('sex', 'lifeStage', 'reproductiveCondition', 'establishmentMeans', 'physiologicalState', 'bodyPart'));
        $this->blanked = array();       // "class.field" => array(uri => number of records blanked)
        $this->kept_other_type = array(); // (Dec 14, 2026) "class.field" => array(uri => number of records): in the terms list, but not as a value term; kept
        // (Dec 21, 2026) rule 7b: the columns named by a term URI (term_named_columns()), and their values that aren't value terms: kept, with a warning
        $this->term_columns = array();    // class => array(field, as in $rec => the column's term URI)
        $this->term_col_kept = array();   // "class.field" => array(uri => number of records)
        $this->term_col_filled = array(); // "class.field" => array('uri' => the column's term URI, 'records' => records with a value in it)
        $this->occ_to_blank = array();  // (Dec 11, 2026) occurrenceID => measurementIDs of its kept MoF rows, for the occurrences rule 7 blanks a value of
        $this->child_parent = array();  // measurementID => parentMeasurementID
        // Rule 8: occurrenceIDs present in the occurrence table; MoF rows pointing to any other occurrenceID are deleted.
        // If the archive has no occurrence table, rule 8 is not applied (false).
        $this->occ_exists = false;
        $this->missing_occ = array('rows' => 0, 'occurrenceIDs' => array());
        // References: old identifier => DOI_URL, by Full Reference Search (see "References" at the top of this file)
        $this->ref_map = array();
        $this->ref_best = array(); // DOI_URL => the reference kept when several have it: array('key' => ranking, 'id' => identifier, 'info' => for the debug report)
        $tbl = "http://rs.tdwg.org/dwc/terms/occurrence";           if($meta = @$tables[$tbl][0]) { $this->occ_exists = array(); self::process_table($meta, 'collect_occ', 'occurrence'); }
        $tbl = "http://rs.tdwg.org/dwc/terms/measurementorfact";    if($meta = @$tables[$tbl][0]) self::process_table($meta, 'collect', 'mof');
        $tbl = "http://eol.org/schema/association";                 if($meta = @$tables[$tbl][0]) self::process_table($meta, 'collect', 'association');
        echo "\nMeasurements to delete (excl. descendants): [".count($this->del_mID)."]";
        echo "\nOccurrences flagged (lost a record): [".count($this->flag_oID)."]";
        if($this->occ_exists === false) echo "\nNo occurrence table: rule 8 (MoF pointing to a missing occurrence) not applied.";
        else {
            $n_occ = count($this->missing_occ['occurrenceIDs']);
            echo "\nMoF rows pointing to a missing occurrence (deleted, excl. descendants): [".$this->missing_occ['rows']."], distinct occurrenceIDs: [$n_occ]";
            if($n_occ) $this->debug['MoF rows pointing to a missing occurrence (deleted)']["rows: ".$this->missing_occ['rows']."; distinct occurrenceIDs: $n_occ"] = '';
        }
        unset($this->missing_occ['occurrenceIDs']); // free memory
        echo "\n";

        // --------------------- References (after pass 1, so only the rows that will be written count; Nov 27, 2026)
        // (Nov 26, 2026) only the references used as referenceID by the kept MoF and association rows, and the kept occurrences (Nov 29, 2026) get a DOI (not those used only by media; taxon's referenceID is removed)
        $this->mof_refs = array();
        // reference.tab is trimmed: a reference is kept only if a row that is written uses it (referenceID or source), in any table:
        // the kept MoF and association rows, the occurrences they keep (rule 6), every taxon (only its source: its referenceID is removed, Nov 29, 2026), and every row of the other extensions (e.g. media, copied as-is)
        $this->used_refs = array(); $this->ref_removed = 0; $this->ref_total = 0; $this->taxon_refID_removed = 0;
        $this->kept_oID = array(); $this->other_ext_refs = array();
        $this->master_ids = array(); $this->ref_in_master = 0; // (Nov 30, 2026) identifiers in the master sources.tsv: kept as they are (see load_master_ids())
        $this->kept_ref_ids = array(); // (Nov 28, 2026) identifiers of the reference.tab rows kept: only these get a new identifier (DOI_URL or prefix)
        $done_tbls = array('http://eol.org/schema/reference/reference' => 'reference', 'http://rs.tdwg.org/dwc/terms/measurementorfact' => 'mof',
                           'http://eol.org/schema/association' => 'association', 'http://rs.tdwg.org/dwc/terms/occurrence' => 'occurrence', 'http://rs.tdwg.org/dwc/terms/taxon' => 'taxon');
        foreach($done_tbls as $tbl => $class) if($class != 'reference' && ($meta = @$tables[$tbl][0])) self::process_table($meta, 'collect_used_refs', $class); // MoF and association first: they decide the occurrences
        foreach($tables as $tbl => $metas) if(!isset($done_tbls[$tbl]) && !in_array($tbl, $this->discarded_rowtypes) && ($meta = @$metas[0])) self::process_table($meta, 'collect_used_refs', 'other'); // (Nov 27) not the tables left out of the output, e.g. media
        $tbl = "http://rs.tdwg.org/dwc/terms/measurementorfact";    if($meta = @$tables[$tbl][0]) self::process_table($meta, 'collect_mof_refs', 'mof');
        $tbl = "http://eol.org/schema/association";                 if($meta = @$tables[$tbl][0]) self::process_table($meta, 'collect_mof_refs', 'association');
        $tbl = "http://rs.tdwg.org/dwc/terms/occurrence";           if($meta = @$tables[$tbl][0]) self::process_table($meta, 'collect_mof_refs', 'occurrence'); // (Nov 29, 2026) the kept occurrences
        unset($this->kept_oID);
        $tbl = "http://eol.org/schema/reference/reference";         if($meta = @$tables[$tbl][0]) self::lookup_reference_DOIs($meta);
        // (Dec 14, 2026) rule 9: the identifiers of the reference table (all its rows, before trimming); null = no reference table, rule not applied
        $this->ref_table_ids = null; $this->dead_refs = array();
        $tbl = "http://eol.org/schema/reference/reference";         if($meta = @$tables[$tbl][0]) { $this->ref_table_ids = array(); self::process_table($meta, 'collect_ref_ids', 'reference'); }
        else Functions::prepend_report_header($this->neo4j_analyzed_folder . "/" . $this->resource_id . "_references_DOI_" . date("Y-m-d") . ".tsv",
                 array(), self::REFERENCES_DOI_COLUMNS); // no reference table: no report, its older dated files are deleted (Dec 14, 2026)

        // --------------------- 2nd pass: write extensions, excluding every record linked to a deleted occurrence or deleted parent measurement
        $this->ref_written = array(); $this->ref_merged = 0; $this->ref_uses_out = array(); // ref_uses_out: the reference IDs the written rows use (for the orphan check)
        $tbl = "http://eol.org/schema/reference/reference";         if($meta = @$tables[$tbl][0]) self::process_table($meta, 'write', 'reference');
        if($this->ref_merged) {
            echo "\nReferences merged (same DOI as another, the better one kept): [{$this->ref_merged}]\n";
            $this->debug['References: identifier replaced by DOI_URL']["merged (same DOI as another reference; the better one kept): {$this->ref_merged}"] = '';
            foreach($this->ref_best as $url => $b) if($b['dropped']) $this->debug['References merged (same DOI): the one kept, then the ones dropped']["$url: kept " . $b['info'] . "; dropped " . implode("; ", $b['dropped'])] = '';
        }
        if($this->supplied_name !== '') {
            $x = "identifiers without a DOI prefixed with \"{$this->supplied_name}_\": " . number_format($this->ref_prefixed);
            echo "\n$x\n"; $this->debug['References: identifier replaced by DOI_URL'][$x] = '';
        }
        $ref_written_ids = $this->ref_written; unset($this->ref_written, $this->ref_best);
        $tbl = "http://rs.tdwg.org/dwc/terms/taxon";                if($meta = @$tables[$tbl][0]) self::process_table($meta, 'write', 'taxon');
        if($this->taxon_refID_removed) { $x = "taxon.tab: referenceID column removed (Nov 29, 2026); taxa that had one: " . number_format($this->taxon_refID_removed); echo "\n$x\n"; $this->debug['References: identifier replaced by DOI_URL'][$x] = ''; }
        $tbl = "http://rs.tdwg.org/dwc/terms/measurementorfact";    if($meta = @$tables[$tbl][0]) self::process_table($meta, 'write', 'mof');
        unset($this->occ_exists); // free memory; only needed for rule 8 on MoF
        $tbl = "http://eol.org/schema/association";                 if($meta = @$tables[$tbl][0]) self::process_table($meta, 'write', 'association');
        $tbl = "http://rs.tdwg.org/dwc/terms/occurrence";           if($meta = @$tables[$tbl][0]) self::process_table($meta, 'write', 'occurrence');
        if(isset($tables['http://eol.org/schema/reference/reference'])) { // (Nov 27, 2026) no orphan in the output reference.tab: every row is used by a written row
            foreach($this->other_ext_refs as $id => $x) $this->ref_uses_out[self::new_ref_id($id)] = ''; // other extensions are copied as-is, with their old IDs
            $orphans = count(array_diff_key($ref_written_ids, $this->ref_uses_out));
            $c = "reference.tab: " . number_format(count($ref_written_ids)) . " rows written, orphans (used by no written row): $orphans";
            echo "\n$c" . ($orphans ? "  WARNING" : "") . "\n"; $this->debug['References: identifier replaced by DOI_URL'][$c] = '';
        }
        unset($ref_written_ids, $this->ref_uses_out, $this->other_ext_refs);
        echo "\nOrphaned occurrences deleted - lost all their records: [".$this->orphans['lost all its records']."]";
        echo "\nOrphaned occurrences deleted - already orphaned in the source: [".$this->orphans['already orphaned in the source']."]\n";
        if($n = $this->orphans['already orphaned in the source']) $this->debug['Orphaned occurrences in the source (deleted)']["count: $n"] = '';
        // (Nov 30, 2026) the terms that deleted rows, each with its number of rows (was the term only), and the deleted-rows file
        // (Dec 18, 2026) with why each is undefined, e.g. "...RO_0002303  (rows: 555; in the terms list as a measurement term, not as an association term)"
        foreach($this->problem_rows as $debug_key => $uris) { arsort($uris); foreach($uris as $uri => $rows) $this->debug[$debug_key]["$uri  (rows: " . number_format($rows)
            . (isset(self::UNDEFINED_EXPECTED[$debug_key]) ? '; ' . self::undefined_why($debug_key, $uri) : '') . ")"] = ''; }
        if($this->deleted_fh) {
            fclose($this->deleted_fh); $this->deleted_fh = null;
            $n = array_sum($this->deleted_counts); arsort($this->deleted_counts);
            echo "\nRows deleted: [" . number_format($n) . "], every one with its reason: [{$this->deleted_file}]";
            $this->debug['Rows deleted (MoF and associations), by reason']["total: " . number_format($n) . "; every row: " . basename($this->deleted_file) . " in " . $this->neo4j_analyzed_folder . "/"] = '';
            foreach($this->deleted_counts as $why => $rows) { echo "\n  $why: " . number_format($rows); $this->debug['Rows deleted (MoF and associations), by reason']["$why  (rows: " . number_format($rows) . ")"] = ''; }
        }
        else echo "\nRows deleted: [0]";
        if($this->warning_fh) { // (Dec 6, 2026) rows kept with a warning
            fclose($this->warning_fh); $this->warning_fh = null;
            $n = array_sum($this->warning_counts); arsort($this->warning_counts);
            echo "\nRows kept with a warning: [" . number_format($n) . "], every one with its warning: [{$this->warning_file}]";
            $this->debug['Rows kept with a warning (MoF, plus blanked values), by warning']["total: " . number_format($n) . "; every row: " . basename($this->warning_file) . " in " . $this->neo4j_analyzed_folder . "/"] = '';
            foreach($this->warning_counts as $why => $rows) { echo "\n  $why: " . number_format($rows); $this->debug['Rows kept with a warning (MoF, plus blanked values), by warning']["$why  (rows: " . number_format($rows) . ")"] = ''; }
        }
        else echo "\nRows kept with a warning: [0]";
        foreach($this->blanked as $class_field => $uris) {
            $n = array_sum($uris);
            echo "\nBlanked [$class_field]: [$n] values, [".count($uris)."] distinct URIs";
            foreach($uris as $uri => $rows) $this->debug["Blanked $class_field (URI not in the terms list)"]["$uri  (records: $rows)"] = '';
        }
        if($this->dead_refs) { // (Dec 14, 2026) rule 9
            arsort($this->dead_refs);
            echo "\nRemoved referenceIDs, a data problem in the source DwCA (used, but no citation in its reference table nor in the master): [" . count($this->dead_refs) . "] IDs, [" . array_sum($this->dead_refs) . "] rows";
            $sec = 'Removed referenceID: data problem in the source DwCA (the ID is used, but the source has no citation for it)';
            foreach($this->dead_refs as $id => $rows) $this->debug[$sec]["$id  (rows: " . number_format($rows) . "; not in the source's reference table, nor in the master sources.tsv)"] = '';
        }
        foreach($this->kept_other_type as $class_field => $uris) { // (Dec 14, 2026)
            echo "\nKept [$class_field], in the terms list but not as a value term: [".array_sum($uris)."] values, [".count($uris)."] distinct URIs";
            foreach($uris as $uri => $rows) $this->debug["Kept $class_field (in the terms list, but not as a value term)"]["$uri  (" . self::term_types($uri) . "; records: $rows)"] = '';
        }
        foreach($this->term_col_filled as $class_field => $c) { // (Dec 21, 2026) rule 7b: the columns named by a term URI that have values
            $kept = (array) @$this->term_col_kept[$class_field];
            $in_list = isset($this->eol_term_names[$c['uri']]) ? "in the terms list as " . self::term_type_list($c['uri']) : "not in the terms list";
            echo "\nColumn [$class_field] (" . $c['uri'] . ", $in_list): [" . number_format($c['records']) . "] records with a value; URIs that are not value terms, kept: ["
               . number_format(array_sum($kept)) . "] values, [" . count($kept) . "] distinct URIs";
            $sec = "Column $class_field, named by a term URI: " . $c['uri'] . " ($in_list)";
            $this->debug[$sec]["records with a value: " . number_format($c['records']) . "; URIs that are not value terms (kept, with a warning): " . number_format(array_sum($kept))] = '';
            arsort($kept);
            foreach($kept as $uri => $rows) $this->debug[$sec]["$uri  (" . (self::term_types($uri) ?: 'not in the terms list') . "; records: $rows)"] = '';
        }
        echo "\n";

        // $this->archive_builder->finalize(TRUE);

        // */
        self::write_row_report_headers();
        foreach(array('deleted_rows', 'warning_rows') as $kind) // (Dec 18, 2026) the deleted-rows summary; (Dec 19, 2026) and the warning-rows summary
            self::write_rows_summary($this->neo4j_analyzed_folder . "/" . $this->resource_id . "_{$kind}_" . date("Y-m-d") . ".tsv");
        // (Dec 10, 2026) always written, starting with when this run was
        Functions::start_print_debug($this->debug, $this->resource_id, $this->neo4j_analyzed_folder,
            array("Dataset: {$this->resource_id}", "Result: " . number_format(array_sum((array) $this->deleted_counts)) . " rows deleted, "
                  . number_format(array_sum((array) $this->warning_counts)) . " rows kept with a warning"));
        unset($this->debug);
    }
    private function write_row_report_headers()
    {   // (Dec 10, 2026) the deleted-rows and warning-rows reports, each with its column row. (Dec 14, 2026) A report with no row is not written
        // (and its older dated files are deleted). (Each run first removes the earlier ones, see remove_old_row_reports().)
        // (Dec 21, 2026) plain tables: no "# Run:"/"# Result:" lines above the column row (they broke the table). When the run was is in the
        // debug report's first lines; each report and its number of rows in its section "Reports of this run" (REPORTS_SECTION).
        $base = $this->neo4j_analyzed_folder . "/" . $this->resource_id;
        foreach(array(array('deleted_rows', self::DELETED_ROWS_COLUMNS, $this->deleted_counts, 'rows deleted, every one with its reason'),
                      array('warning_rows', self::WARNING_ROWS_COLUMNS, $this->warning_counts, 'rows kept with a warning, every one with its warning')) as [$kind, $columns, $counts, $what]) {
            $file = "{$base}_{$kind}_" . date("Y-m-d") . ".tsv";
            if(Functions::prepend_report_header($file, array(), $columns)) $this->debug[self::REPORTS_SECTION][number_format(array_sum((array) $counts)) . " $what: " . basename($file)] = '';
        }
    }
    const REPORTS_SECTION = 'Reports of this run (tables in neo4j_analyzed/)'; // (Dec 21, 2026) in the debug report
    private function lookup_reference_DOIs($meta)
    {   // Pass 0: the DOI of every reference, by Full Reference Search (same code, same cache). Fills $this->ref_map (old identifier => DOI_URL)
        // for 'matched' and 'possible' only, and writes every reference's result to neo4j_analyzed/[resource_id]_references_DOI_[date].tsv.
        require_library('connectors/GenerateTB_Files_Functions');
        require_library('connectors/FullReferenceSearchAPI');
        $this->frs = new FullReferenceSearchAPI($this->frs_options); // the run's options (none: its defaults, author/title checks and DataCite on, as the tool)
        $o = "Full Reference Search options: " . (!empty($this->frs_options['min_year']) ? "min_year " . (int) $this->frs_options['min_year'] . " (references published before it are skipped, not searched)" : "no year limit")
           . "; DataCite " . ($this->frs->datacite_search ? "on" : "off (CrossRef only)")
           . "; other-year search " . ($this->frs->other_year_search ? "on" : "off"); // OTHER YEAR (Dec 4, 2026)
        echo "\n$o\n"; $this->debug['References: identifier replaced by DOI_URL'][$o] = '';
        $this->frs->report_open($this->resource_id . "_reference"); // the tool's own report + guide, in Reference_maintenance/
        $file = $this->neo4j_analyzed_folder . "/" . $this->resource_id . "_references_DOI_" . date("Y-m-d") . ".tsv";
        $this->ref_tsv = fopen($file, 'w');
        fwrite($this->ref_tsv, implode("\t", self::REFERENCES_DOI_COLUMNS) . "\n");
        $this->ref_tsv_file = $file;
        $this->ref_counts = array(); $this->frs_stopped = false; $this->ref_done = 0;
        // the estimate, before the first call to CrossRef: how many references are new (about 3 seconds each) and how many are cached
        self::load_master_ids(); // (Nov 30, 2026) before the estimate: a reference already in the master isn't searched
        $this->ref_texts = array();
        self::process_table($meta, 'collect_ref_text', 'reference');
        $estimate = $this->frs->count_references_to_search($this->ref_texts); unset($this->ref_texts);
        $u = "References used as referenceID by the MoF, associations or occurrences: " . number_format(count($this->mof_refs)) . " (only these are searched; the others keep their identifier)";
        echo "\n$u\n"; $this->debug['References: identifier replaced by DOI_URL'][$u] = '';
        echo "\nReferences: looking up their DOIs with Full Reference Search.\n" . FullReferenceSearchAPI::estimate_text($estimate) . "\n";
        $this->debug['References: identifier replaced by DOI_URL'][FullReferenceSearchAPI::estimate_text($estimate)] = '';
        self::progress_modulo($meta->file_uri); // counts reference.tab's lines (cached)
        $this->ref_modulo = ($this->line_counts[$meta->file_uri] >= 100000) ? 100000 : 100; // (Dec 16, 2026) "references: N done" every 100,000 for a reference.tab of 100,000 rows or more (was 1,000 since Dec 5), else every 100
        self::process_table($meta, 'collect_ref', 'reference');
        fclose($this->ref_tsv);
        $by = array(); foreach((array) $this->ref_counts as $status => $n) $by[] = "$status " . number_format($n);
        Functions::prepend_report_header($this->ref_tsv_file); // (Dec 14, 2026) no reference looked up: no report. (Dec 21, 2026) a plain table; its counts are in the debug report
        if(file_exists($this->ref_tsv_file)) $this->debug[self::REPORTS_SECTION][number_format($this->ref_done) . " references looked up" . ($by ? " (" . implode(', ', $by) . ")" : '') . ": " . basename($this->ref_tsv_file)] = '';
        $frs_report = $this->frs->report_close("reference.tab of " . $this->resource_id . " (analyze_MoF)");
        unset($this->frs, $this->ref_tsv);
        if($frs_report) $this->debug['References: identifier replaced by DOI_URL']["Full Reference Search report: " . basename($frs_report['file']) . " (+ _guide.txt) in Reference_maintenance/"] = '';
        $t = "reference.tab trimmed: " . number_format($this->ref_removed) . " of " . number_format($this->ref_total) . " rows removed (identifier not used as referenceID or source by any row that is written); " . number_format($this->ref_total - $this->ref_removed) . " kept";
        echo "\n$t\n"; $this->debug['References: identifier replaced by DOI_URL'][$t] = '';
        $k = "references already in the master sources.tsv, kept as they are (not searched, not prefixed): " . number_format($this->ref_in_master); // (Nov 30, 2026)
        echo "\n$k\n"; $this->debug['References: identifier replaced by DOI_URL'][$k] = '';
        $replaced = count($this->ref_map);
        echo "\nReferences: [" . number_format($this->ref_done) . "] looked at, identifier replaced by DOI_URL: [" . number_format($replaced) . "] ";
        foreach($this->ref_counts as $status => $n) { echo "[$status: $n] "; $this->debug['References: identifier replaced by DOI_URL']["$status: $n"] = ''; }
        $this->debug['References: identifier replaced by DOI_URL']["identifiers replaced (matched + possible): $replaced; every reference: " . basename($file)] = '';
        if($this->frs_stopped) echo "\nWARNING: CrossRef kept asking us to slow down (HTTP 429/503): the remaining references were not searched and keep their identifiers. Run again later.";
        echo "\nEvery reference with its result: [$file]\n";
    }
    private function load_master_ids()
    {   // (Nov 30, 2026) the identifiers of the master sources.tsv (TB_files/22776838_*/input_files/; the folder name follows the Zenodo title).
        // A reference whose identifier is already there (e.g. every reference of a new-model TB dataset: ConvertNewModel_2DwCA takes them from the
        // master) is kept exactly as it is: not searched for a DOI and not prefixed with supplied_name, so it still matches the master.
        // A legacy DwCA's own identifiers (e.g. hashes) aren't in the master, so they are handled as before. No master found: a WARNING, and all are handled as before.
        $file = @glob(rtrim(CONTENT_RESOURCE_LOCAL_PATH, '/') . "/TB_files/22776838_*/input_files/sources.tsv")[0];
        if(!$file || !($fh = fopen($file, 'r'))) { $w = "WARNING: the master sources.tsv (TB_files/22776838_*/input_files/) not found: no reference is kept as a master identifier"; echo "\n$w\n"; $this->debug['References: identifier replaced by DOI_URL'][$w] = ''; return; }
        $col = array_search('identifier', explode("\t", rtrim((string) fgets($fh), "\r\n"))); if($col === false) $col = 0;
        while(($line = fgets($fh)) !== false) if(($id = trim((string) @explode("\t", rtrim($line, "\r\n"))[$col])) !== '') $this->master_ids[$id] = ''; // plain tab split: a '"' in a citation must not join lines
        fclose($fh);
        $m = "master sources.tsv: " . number_format(count($this->master_ids)) . " identifiers [" . basename(dirname(dirname($file))) . "]";
        echo "\n$m\n"; $this->debug['References: identifier replaced by DOI_URL'][$m] = '';
    }
    private function lookup_reference_DOI($rec)
    {   // one reference: its DOI_URL in ref_map when Full Reference Search gives 'matched' or 'possible'
        $id = (string) @$rec['identifier']; $full = (string) @$rec['full_reference'];
        $this->ref_total++;
        if($id === '' || !isset($this->used_refs[$id])) { $this->ref_removed++; return; } // (Nov 26-27, 2026) not used (referenceID or source) by any row that is written: removed, before any CrossRef lookup
        $this->kept_ref_ids[$id] = ''; // (Nov 28, 2026) a reference.tab row that is kept
        $this->ref_done++;
        if(isset($this->master_ids[$id])) { $status = 'in the master sources.tsv: kept as it is (not searched, not prefixed)'; $this->ref_in_master++; } // (Nov 30, 2026)
        elseif(!isset($this->mof_refs[$id])) $status = 'not searched (not used as referenceID by the MoF, associations or occurrences)'; // (Nov 26, 2026; Nov 29: + occurrences; taxa not searched) only those get a DOI; e.g. one used only by media keeps its identifier
        elseif($this->frs_stopped) $status = 'not searched (CrossRef asked us to slow down)';
        else {
            $r = $this->frs->find_DOI($full, '', $id); // (Nov 27, 2026) with its identifier: a person's ID (ORCID, FishBase or WoRMS person page) is never searched
            $this->frs->report_row($id, $full, $r); // the tool's report (a 'stop' isn't written)
            $status = $r['status'];
            if($status == 'stop') { $this->frs_stopped = true; $status = 'not searched (CrossRef asked us to slow down)'; }
            elseif(in_array($status, array('matched', 'possible')) && ($url = (string) @$r['DOI_URL']) !== '')
            {
                $this->ref_map[$id] = $url = str_replace(';', '%3B', $url); // ';' separates referenceIDs, so it's percent-encoded (old SICI DOIs end in ";2"); doi.org reads it the same
                self::rank_reference($url, $id, $full, $r);
            }
        }
        @$this->ref_counts[$status]++;
        $clean = fn($s) => str_replace(array("\t", "\r", "\n"), ' ', (string) $s);
        fwrite($this->ref_tsv, implode("\t", array_map($clean, array($id, $status, $this->ref_map[$id] ?? '', self::new_ref_id($id), $full))) . "\n");
        if($this->ref_done % ($this->ref_modulo ?? 100) == 0) { fflush($this->ref_tsv); echo "\n  references: " . number_format($this->ref_done) . " done, " . number_format(count($this->ref_map)) . " with a DOI"; }
    }
    private function rank_reference($url, $id, $full, $r)
    {   // MERGE: of the references with the same DOI_URL, the one to keep (see "References" at the top): the highest key wins; on a tie, the first one
        $agree = preg_match_all('/\b(?:journal|volume|issue|year|page|author|title)=(?:OK|nearly|first page|next to it|in the citation)\b/', (string) @$r['checks']);
        $parts = 0; foreach(array('author', 'year', 'journal', 'volume', 'issue', 'page') as $k) if(trim((string) @$r["parsed_$k"]) !== '') $parts++;
        $changes = count((array) @$r['change_codes']);
        $key = array($r['status'] == 'matched' ? 1 : 0, $agree, $parts, -$changes, mb_strlen(trim($full)));
        $info = "$id ({$r['status']}, $agree agree, $parts parts read, $changes clean-ups, " . mb_strlen(trim($full)) . " characters)";
        $best = $this->ref_best[$url] ?? null;
        if(!$best) { $this->ref_best[$url] = array('key' => $key, 'id' => $id, 'info' => $info, 'dropped' => array()); return; }
        if($key > $best['key']) { $this->ref_best[$url] = array('key' => $key, 'id' => $id, 'info' => $info, 'dropped' => array_merge($best['dropped'], array($best['info']))); return; }
        $this->ref_best[$url]['dropped'][] = $info;
    }
    private function remove_dead_reference_ids($class, $rec)
    {   /* (Dec 14, 2026) rule 9: $rec's referenceID without the IDs that have no citation: not in the DwCA's reference table (ref_table_ids, all its
           rows) and not in the master sources.tsv (master_ids). Each removed ID: a line in the warning-rows report, counted for the debug report.
           The other IDs keep their order and separator. No reference table: unchanged (rule not applied). */
        $value = (string) @$rec['referenceID'];
        if($this->ref_table_ids === null || trim($value) === '') return $value;
        $keep = array(); $dead = array();
        foreach(self::split_reference_ids($value) as $id) {
            if(isset($this->ref_table_ids[$id]) || isset($this->master_ids[$id])) $keep[] = $id; else $dead[] = $id;
        }
        if(!$dead) return $value;
        foreach($dead as $id) {
            @$this->dead_refs[$id]++;
            @$this->warning_counts["removed $class.referenceID: no citation in the source DwCA (a data problem in the source)"]++;
            $why = "removed referenceID $id: a data problem in the source DwCA, which uses this ID but has no citation for it (not in its reference table, nor in the master sources.tsv)";
            if($class == 'association') $row = array('association', @$rec['associationID'], @$rec['occurrenceID'], @$rec['associationType'], @$rec['targetOccurrenceID'], '', $why);
            elseif($class == 'occurrence') $row = array('occurrence', '', @$rec['occurrenceID'], '', '', '', $why);
            else $row = array('MoF', @$rec['measurementID'], @$rec['occurrenceID'], @$rec['measurementType'], @$rec['measurementValue'], @$rec['parentMeasurementID'], $why);
            self::write_warning_row($row);
        }
        $v = self::protect_sici_dois($value);
        return implode(str_contains($v, ';') ? ';' : (str_contains($v, '|') ? '|' : ';'), $keep);
    }
    private function map_reference_ids($value)
    {   // referenceID(s), e.g. "a1;b2" or "density|TRY|mass" (Nov 26, 2026: TreeCarbonEstimates joins them with "|"): each old identifier replaced by
        // its DOI_URL (ref_map); duplicates removed, order kept, joined again with the separator the value used
        $value = (string) $value;
        if($value === '' || (!$this->ref_map && $this->supplied_name === '')) return $value;
        $ids = array();
        foreach(self::split_reference_ids($value) as $id) $ids[self::new_ref_id($id)] = '';
        $v = self::protect_sici_dois($value); // (Nov 30, 2026) the ';' inside an old-style DOI is not a separator
        return implode(str_contains($v, ';') ? ';' : (str_contains($v, '|') ? '|' : ';'), array_keys($ids));
    }
    private function new_ref_id($id)
    {   // (Nov 27, 2026) a reference's identifier in the output: its DOI_URL; else, with "supplied_name", the prefixed identifier
        // (only a kept reference, and not one already prefixed); else the identifier as it is
        // (Nov 28, 2026) only an identifier of a reference.tab row that is kept (kept_ref_ids). used_refs also has every source value (e.g. a web
        // page), and a referenceID with no reference row; those are never renamed: 'AmphibiaW_http://amphibiaweb.org/...' was wrong.
        if(isset($this->ref_map[$id])) return $this->ref_map[$id];
        if(isset($this->master_ids[$id])) return $id; // (Nov 30, 2026) a master identifier is never renamed (never in ref_map either: not searched)
        $p = $this->supplied_name . '_';
        if($this->supplied_name !== '' && isset($this->kept_ref_ids[$id]) && strpos($id, $p) !== 0) return $p . $id;
        return $id;
    }
    private function map_source($value)
    {   // (Nov 27, 2026) a source that is a reference identifier (whole, or ';'/'|' parts) gets that reference's new identifier; any other source is kept
        $value = (string) $value;
        if($value === '') return $value;
        if(isset($this->kept_ref_ids[$value])) return self::new_ref_id($value); // (Nov 28, 2026) only a reference.tab identifier, not any source value
        if(!preg_match('/[;|]/', $value)) return $value;
        $parts = self::split_reference_ids($value); $hit = false;
        foreach($parts as $k => $id) if(isset($this->kept_ref_ids[$id])) { $parts[$k] = self::new_ref_id($id); $hit = true; }
        return $hit ? implode(str_contains($value, ';') ? ';' : '|', $parts) : $value;
    }
    public static function split_reference_ids($value)
    {   // "a1;b2", "a1|b2" or "a1; b2" -> array('a1', 'b2'): the identifiers in a referenceID value
        // (Nov 30, 2026) the ';' of an old-style (SICI) DOI is not a separator, e.g. https://doi.org/10.1577/1548-8659(1967)96[407:MFMHME]2.0.CO;2
        // stays whole (was split into '...2.0.CO' and '2', so its reference.tab row was trimmed as unused). Same rule as LegacyDwCAMaintenanceAPI::conv_reference_ids().
        $parts = preg_split('/[;|]/', self::protect_sici_dois((string) $value));
        return array_values(array_filter(array_map(fn($x) => trim(str_replace("\x01", ';', $x)), $parts), fn($x) => $x !== ''));
    }
    public static function protect_sici_dois($value)
    {   // the ';' before the last part of an old-style DOI ("CO;2", "co;2-3") -> \x01, so it isn't taken as a separator
        return preg_replace('/(co);(\d(?:-[0-9a-z])?)(?=\s*(?:;|\||$))/i', "$1\x01$2", (string) $value);
    }
    private function is_measurement_deleted($mID)
    {   // true if this measurement or any of its ancestors (via parentMeasurementID) is deleted
        $seen = array();
        while($mID && !isset($seen[$mID])) {
            if(isset($this->del_mID[$mID])) return true;
            $seen[$mID] = '';                       // guards against circular parentMeasurementID references
            $mID = @$this->child_parent[$mID];      // walk up to parent; stops at a top-level row (not in child_parent)
        }
        return false;
    }
    private function mof_problems($rec)
    {   // returns array(debug_key => uri) of the undefined terms in this MoF row; empty array if the row is fine
        $ret = array();
        $mValue = (string) @$rec['measurementValue']; // (string): a column the MoF doesn't have is null (PHP 8.1+ deprecation in substr/strtolower)
        $mType = (string) @$rec['measurementType'];
        // (Dec 6, 2026) a value URI that is a `measurement` term is kept (reported in the warning file, mof_warnings()), not deleted
        if(substr($mValue, 0, 4) == 'http' && !isset($this->eol_term_values[$mValue]) && !isset($this->eol_term_measurements[$mValue])) $ret['Undefined mValue'] = $mValue;
        if(isset($this->eol_term_associations[$mType])) { // (Dec 5, 2026, spec E) an association term as mType: a regular trait if mValue is a value term (warning, mof_warnings())
            if(!isset($this->eol_term_values[$mValue])) $ret['mType is an EOL association term, but measurementValue is not a value term'] = $mType;
        }
        elseif(strtolower((string) @$rec['measurementOfTaxon']) == 'true') {     // trait row: mType must be a measurement term
            // (Dec 7, 2026) a value term as mType is kept, with a warning (mof_warnings()), not deleted
            if(!isset($this->eol_term_measurements[$mType]) && !isset($this->eol_term_values[$mType])) $ret['Undefined mType'] = $mType;
        }
        else {                                                      // context or child row: mType must be a measurement or metadata term
            // (Dec 7, 2026) a value term as mType is kept, with a warning (mof_warnings()), not deleted
            if(!isset($this->eol_term_measurements[$mType]) && !isset($this->eol_term_metadata[$mType]) && !isset($this->eol_term_values[$mType]))
                $ret['Undefined mType of a context/child row'] = $mType;
        }
        return $ret;
    }
    private function mof_kept($rec)
    {   // (Nov 27, 2026) the write pass's tests for a MoF row, also used before it (collect_used_refs, collect_mof_refs)
        $oID = @$rec['occurrenceID'];
        if($oID && $this->occ_exists !== false && !isset($this->occ_exists[$oID])) return false; // rule 8
        if(self::mof_problems($rec)) return false;                                                  // rules 1-3
        if(self::is_measurement_deleted(@$rec['measurementID'])) return false;                      // its parent/ancestor was deleted
        return true;
    }
    private function remove_old_row_reports()
    {   // (Dec 8, 2026) remove this resource's earlier deleted-rows and warning-rows files, of any date, so an older one can't describe rows
        // this run kept. (Dec 10, 2026) each run then writes both again (Dec 14, 2026: only those with a row), see write_row_report_headers(); so do the debug and references_DOI reports.
        foreach(array('deleted_rows', 'deleted_rows_summary', 'warning_rows', 'warning_rows_summary') as $kind) { // (Dec 18-19, 2026) + their summaries
            foreach((array) glob($this->neo4j_analyzed_folder . "/" . $this->resource_id . "_{$kind}_*.tsv") as $f) {
                if(!preg_match('/_' . $kind . '_\d{4}-\d{2}-\d{2}\.tsv$/', $f)) continue;
                if(unlink($f)) echo "\nRemoved the earlier report: [$f]";
            }
        }
    }
    private function log_deleted_row($class, $rec)
    {   // (Nov 30, 2026) a MoF or association row the write pass deletes -> neo4j_analyzed/[resource_id]_deleted_rows_[date].tsv, with its reason
        // (the same tests as mof_kept() / assoc_kept()); counted by reason for the run log and the debug report
        if($class == 'mof') {
            $oID = @$rec['occurrenceID'];
            if($oID && $this->occ_exists !== false && !isset($this->occ_exists[$oID])) $why = array('occurrence not in the occurrence table (rule 8)');
            elseif($p = self::mof_problems($rec)) { $why = array(); foreach($p as $k => $uri) $why[] = self::why_undefined($k, $uri); }
            else $why = array('its parent or ancestor measurement was deleted');
            $row = array('MoF', @$rec['measurementID'], $oID, @$rec['measurementType'], @$rec['measurementValue'], @$rec['parentMeasurementID']);
        }
        else {
            $why = array(self::why_undefined('Undefined aType', (string) @$rec['associationType']));
            $row = array('association', @$rec['associationID'], @$rec['occurrenceID'], @$rec['associationType'], @$rec['targetOccurrenceID'], '');
        }
        $why = implode('; ', $why);
        @$this->deleted_counts[$why]++;
        if(!$this->deleted_fh) {
            $this->deleted_file = $this->neo4j_analyzed_folder . "/" . $this->resource_id . "_deleted_rows_" . date("Y-m-d") . ".tsv";
            $this->deleted_fh = fopen($this->deleted_file, 'w');
            fwrite($this->deleted_fh, implode("\t", self::DELETED_ROWS_COLUMNS) . "\n");
        }
        $clean = fn($x) => str_replace(array("\t", "\r", "\n"), ' ', (string) $x);
        fwrite($this->deleted_fh, implode("\t", array_map($clean, array_merge($row, array($why)))) . "\n");
    }
    private function mof_warnings($rec)
    {   // (Dec 6, 2026) a kept MoF row worth a warning: its measurementValue is a `measurement` term, not a `value` term
        $mValue = (string) @$rec['measurementValue'];
        $ret = array();
        if(substr($mValue, 0, 4) == 'http' && !isset($this->eol_term_values[$mValue]) && isset($this->eol_term_measurements[$mValue]))
            $ret['mValue is an EOL measurement term, not a value term'] = $mValue;
        // (Dec 5, 2026, spec E) an association term as mType, with a value term in mValue (e.g. "have host: vertebrates"): kept as a regular trait
        $mType = (string) @$rec['measurementType'];
        if(isset($this->eol_term_associations[$mType])) {
            if(isset($this->eol_term_values[$mValue]))
                $ret['mType is an EOL association term; kept as a regular trait (value term in measurementValue)'] = $mType;
        }
        // (Dec 7, 2026) a value term as mType (e.g. Body Type's https://www.wikidata.org/entity/Q13415392): kept, was deleted
        elseif(strtolower((string) @$rec['measurementOfTaxon']) == 'true') {
            if(!isset($this->eol_term_measurements[$mType]) && isset($this->eol_term_values[$mType]))
                $ret['mType is an EOL value term, not a measurement term'] = $mType;
        }
        elseif(!isset($this->eol_term_measurements[$mType]) && !isset($this->eol_term_metadata[$mType]) && isset($this->eol_term_values[$mType]))
            $ret['mType of a context/child row is an EOL value term, not a measurement or metadata term'] = $mType;
        return $ret;
    }
    private function log_warning_row($rec, $warnings)
    {   // (Dec 6, 2026) a MoF row kept with a warning -> neo4j_analyzed/[resource_id]_warning_rows_[date].tsv, like log_deleted_row()
        $why = array(); foreach($warnings as $k => $uri) $why[] = "$k: $uri";
        $why = implode('; ', $why);
        @$this->warning_counts[$why]++;
        self::write_warning_row(array('MoF', @$rec['measurementID'], @$rec['occurrenceID'], @$rec['measurementType'], @$rec['measurementValue'], @$rec['parentMeasurementID'], $why));
    }
    public function write_rows_summary($deleted_file)
    {   /* (Dec 19, 2026) a warning-rows report too (was write_deleted_rows_summary()): [..]_warning_rows_[date].tsv -> [..]_warning_rows_summary_[date].tsv,
           with its "warning" column; a row with no type (e.g. a blanked occurrence value) has no name and no "in the terms list as".
           (Dec 18, 2026) the deleted-rows report summed up: one row per distinct measurementType (MoF) or associationType (association) and
           reason, with the type's name and type(s) in the terms list and its number of rows; by table, most rows first. E.g. for GloBI:
             association  http://purl.obolibrary.org/obo/RO_0002303  habitat  measurement  Undefined aType: http://purl.obolibrary.org/obo/RO_0002303  555
           (Jan 2, 2027) with the term the reason is about, its name and type(s) in the terms list, before rows. E.g. Brazilian Flora (the type is
           in the list; its value isn't):
             MoF  .../RO_0002303  habitat  measurement  Undefined mValue (not in the terms list): .../ENVO_00002031  .../ENVO_00002031  (blank)  not in the terms list  6971
           -> the deleted-rows report's name with "_deleted_rows_summary_" (same folder, same date). Read from the report itself, so it can also
           be made for an existing report: new AnalyzeMoF_API(false, [resource_id]_analyzed, '') -> write_rows_summary([its file]).
           No deleted row: no file, and the summary's older dated files are deleted. Returns true when written. */
        if(!preg_match('/_(deleted|warning)_rows_(\d{4}-\d\d-\d\d\.tsv)$/', $deleted_file, $km)) return false;
        $warn = ($km[1] == 'warning'); $col = $warn ? 'warning' : 'reason';
        $summary = substr($deleted_file, 0, -strlen($km[0])) . "_{$km[1]}_rows_summary_{$km[2]}";
        $groups = array(); $total = 0;
        if(is_file($deleted_file) && ($fh = fopen($deleted_file, 'r'))) {
            $cols = null;
            while(($line = fgets($fh)) !== false) {
                $line = rtrim($line, "\r\n");
                if($line === '' || substr($line, 0, 2) == '# ') continue; // the report's header lines
                $f = explode("\t", $line);
                if($cols === null) { $cols = array_flip($f); continue; } // its column row (DELETED_ROWS_COLUMNS or WARNING_ROWS_COLUMNS)
                $key = implode("\t", array((string) @$f[$cols['table']], (string) @$f[$cols['measurementType or associationType']], (string) @$f[$cols[$col]]));
                $groups[$key] = ($groups[$key] ?? 0) + 1; $total++;
            }
            fclose($fh);
        }
        if(!$groups) { Functions::remove_dated_reports($summary, 'nothing to report in this run'); return false; }
        if(!isset($this->eol_term_names)) self::initial(); // made for an existing report: the terms list isn't loaded yet
        // a report from before Dec 18, 2026 has "Undefined aType: [URI]" etc.: its reason is said the new way (why_undefined()), against today's terms list
        $up = array();
        foreach($groups as $key => $rows) {
            list($table, $type, $why) = explode("\t", $key, 3);
            $parts = array();
            foreach(explode('; ', $why) as $w) $parts[] = preg_match('/^(Undefined [^:(]+): (\S+)$/', $w, $m) && isset(self::UNDEFINED_EXPECTED[$m[1]]) ? self::why_undefined($m[1], $m[2]) : $w;
            $k = "$table\t$type\t" . implode('; ', $parts);
            $up[$k] = ($up[$k] ?? 0) + $rows;
        }
        $groups = $up;
        uksort($groups, function($a, $b) use ($groups) {
            $ta = explode("\t", $a)[0]; $tb = explode("\t", $b)[0];
            return $ta !== $tb ? strcmp($ta, $tb) : ($groups[$b] <=> $groups[$a] ?: strcmp($a, $b));
        });
        if(!($out = fopen($summary, 'w'))) { echo "\nWARNING: cannot write [$summary]\n"; return false; }
        $columns = $warn ? self::WARNING_SUMMARY_COLUMNS : self::DELETED_SUMMARY_COLUMNS;
        fwrite($out, implode("\t", $columns) . "\n");
        foreach($groups as $key => $rows) {
            list($table, $type, $why) = explode("\t", $key, 3);
            $as = $type === '' ? '' : self::term_type_list($type);
            $terms = self::summary_reason_terms($why); // (Jan 2, 2027) the term(s) the reason is about, with their name and type(s) in the terms list
            $t_names = array(); $t_as = array();
            foreach($terms as $u) { $t_names[] = (string) @$this->eol_term_names[$u]; $t_as[] = ($x = self::term_type_list($u)) !== '' ? $x : 'not in the terms list'; }
            fwrite($out, implode("\t", array($table, $type, (string) @$this->eol_term_names[$type], $type === '' ? '' : ($as !== '' ? $as : 'not in the terms list'), $why,
                implode(' | ', $terms), implode(' | ', $t_names), implode(' | ', $t_as), $rows)) . "\n");
        }
        fclose($out);
        // (Dec 21, 2026) a plain table (no "# Run:" lines); what it sums up goes in the debug report's "Reports of this run" (when run by analyze_MoF)
        $ok = true;
        if(isset($this->debug)) $this->debug[self::REPORTS_SECTION][number_format($total) . ($warn ? " rows kept with a warning" : " rows deleted") . " (" . basename($deleted_file)
            . "), summed up in " . number_format(count($groups)) . " rows, one per type and $col: " . basename($summary)] = '';
        if($ok) echo "\n" . ($warn ? "Rows kept with a warning" : "Deleted rows") . " by type and $col: [$summary]\n";
        return $ok;
    }
    private static function summary_reason_terms($why)
    {   /* (Jan 2, 2027) for the summaries' "term the reason is about": the first URI of each part of a reason or warning ("; " between parts), e.g.
             "Undefined mValue (not in the terms list): http://purl.obolibrary.org/obo/ENVO_00002031" -> ENVO_00002031's URI
             "Q1759450 https://www.wikidata.org/entity/Q3770571 (polyphenism) is in the terms list as measurement, not value, but it was kept (column ...)" -> Q3770571's
           (a "(column [URI])" is where the value was, not the term). A part without a URI (e.g. "its parent or ancestor measurement was deleted") adds none. */
        $terms = array();
        foreach(explode('; ', (string) $why) as $part)
            if(preg_match('~https?://[^\s;,)]+~', $part, $m)) $terms[rtrim($m[0], '.')] = '';
        return array_keys($terms);
    }
    // (Dec 18, 2026) what an "Undefined ..." term should have been, for its reason (why_undefined())
    const UNDEFINED_EXPECTED = array('Undefined aType' => 'an association term', self::KEPT_ATYPE_KEY => 'an association term', 'Undefined mValue' => 'a value or measurement term',
        'Undefined mType' => 'a measurement or value term', 'Undefined mType of a context/child row' => 'a measurement, metadata or value term');
    private function why_undefined($key, $uri)
    {   /* (Dec 18, 2026) a deleted row's reason says why the term is undefined: it isn't in the terms list at all, or it is there as another type.
             Undefined aType (not in the terms list): http://purl.obolibrary.org/obo/RO_0002555
             Undefined aType (in the terms list as a measurement term, not as an association term): http://purl.obolibrary.org/obo/RO_0002303
           Was "$key: $uri". Other reasons (e.g. "mType is an EOL association term, but ...") stay "$key: $uri". */
        if(!isset(self::UNDEFINED_EXPECTED[$key])) return "$key: $uri";
        return "$key (" . self::undefined_why($key, $uri) . "): $uri";
    }
    private function undefined_why($key, $uri)
    {   // (Dec 18, 2026) "not in the terms list", or e.g. "in the terms list as a measurement term, not as an association term"
        $as = self::term_type_list($uri);
        if($as === '') return 'not in the terms list';
        $t = str_replace(', ', '/', $as);
        return 'in the terms list as ' . ($as === 'another type' ? 'another type' : (preg_match('/^[aeiou]/', $t) ? 'an ' : 'a ') . "$t term") . ', not as ' . self::UNDEFINED_EXPECTED[$key];
    }
    private function term_type_list($uri)
    {   // (Dec 18, 2026) every type the terms list has $uri as (measurement, association, metadata, value); '' if it isn't in the terms list
        $t = array();
        foreach(array('measurement' => 'eol_term_measurements', 'association' => 'eol_term_associations', 'metadata' => 'eol_term_metadata', 'value' => 'eol_term_values') as $k => $v)
            if(isset($this->{$v}[$uri])) $t[] = $k;
        if(!$t && isset($this->eol_term_names[$uri])) $t[] = 'another type';
        return implode(', ', $t);
    }
    private function term_types($uri)
    {   // (Dec 14, 2026) the terms list's type(s) of a URI, other than value, e.g. "metadata"; '' if the URI isn't in the terms list
        $types = array();
        if(isset($this->eol_term_measurements[$uri])) $types[] = 'measurement';
        if(isset($this->eol_term_associations[$uri])) $types[] = 'association';
        if(isset($this->eol_term_metadata[$uri]))     $types[] = 'metadata';
        if(!$types && isset($this->eol_term_names[$uri])) $types[] = 'another type';
        return implode(', ', $types);
    }
    private function log_blanked_row($class, $rec, $field, $uri, $types = '')
    {   // (Dec 11, 2026) a value blanked by rule 7 (URI not in EOL values): the row is kept, so it goes to the warning-rows report, one line per blanked value.
        // Counted by field (not by URI) in the summary; the counts by URI stay in the main report ("Blanked [class.field]").
        if($types !== '') { // (Dec 14, 2026) in the terms list as another type: kept, not blanked
            $name = (string) @$this->eol_term_names[$uri];
            @$this->warning_counts["$class.$field is in the terms list, but not as a value term (kept)"]++;
            $why = "$field $uri" . ($name !== '' ? " ($name)" : '') . " is in the terms list as $types, not value, but it was kept";
        }
        else {
            @$this->warning_counts["blanked $class.$field (URI not in the terms list)"]++;
            $why = "blanked $field (URI not in the terms list): $uri";
        }
        self::write_warning_row(self::warning_row($class, $rec, $why));
    }
    private function warning_row($class, $rec, $why)
    {   // one line of the warning-rows report for a kept row of $class ('mof', 'association' or 'occurrence'), with its warning
        if($class == 'association') return array('association', @$rec['associationID'], @$rec['occurrenceID'], @$rec['associationType'], @$rec['targetOccurrenceID'], '', $why);
        if($class == 'occurrence') { // the measurementIDs of its kept MoF rows (Traits.tsv has no occurrenceID), joined with '|'
            $mIDs = (array) @$this->occ_to_blank[(string) @$rec['occurrenceID']];
            return array('occurrence', implode('|', $mIDs), @$rec['occurrenceID'], '', '', '', $why);
        }
        return array('MoF', @$rec['measurementID'], @$rec['occurrenceID'], @$rec['measurementType'], @$rec['measurementValue'], @$rec['parentMeasurementID'], $why);
    }
    private function term_named_columns($meta)
    {   /* (Dec 21, 2026) rule 7b: the columns of a table whose term is a URI outside SCHEMA_NAMESPACES, i.e. named by a term, e.g. the
           Data Managers' https://www.wikidata.org/entity/Q1759450 and http://purl.obolibrary.org/obo/UBERON_0000061 (Botany Literature).
           Returns array(field, as in $rec (Functions::shorten_record()) => the column's term URI). */
        $cols = array();
        foreach($meta->fields as $f) {
            $term = (string) @$f['term'];
            if(substr($term, 0, 4) != 'http') continue;
            foreach(self::SCHEMA_NAMESPACES as $ns) if(strpos($term, $ns) === 0) continue 2;
            $cols[key(Functions::shorten_record(array($term => '')))] = $term;
        }
        return $cols;
    }
    private function log_term_column_row($class, $rec, $field, $col_uri, $uri)
    {   /* (Dec 21, 2026) rule 7b: a URI value, in a column named by a term URI, that is not a value term. It is kept (not blanked as in rule 7:
           these columns are the Data Managers' own), and the row goes in the warning-rows report: the reason says whether the URI is not in the
           terms list, or is there as another type. E.g. Botany Literature: Q1759450 https://www.wikidata.org/entity/Q3770571 (polyphenism),
           a measurement term, on 231 rows. */
        if(($types = self::term_types($uri)) !== '') {
            $name = (string) @$this->eol_term_names[$uri];
            @$this->warning_counts["$class.$field (column $col_uri) has a URI in the terms list, but not as a value term (kept)"]++;
            $why = "$field $uri" . ($name !== '' ? " ($name)" : '') . " is in the terms list as $types, not value, but it was kept (column $col_uri)";
        }
        else {
            @$this->warning_counts["$class.$field (column $col_uri) has a URI not in the terms list (kept)"]++;
            $why = "$field $uri is not in the terms list, but it was kept (column $col_uri)";
        }
        self::write_warning_row(self::warning_row($class, $rec, $why));
    }
    private function write_warning_row($row)
    {   // one line of the warning-rows report; the file and its column row are made with the first line
        if(!$this->warning_fh) {
            $this->warning_file = $this->neo4j_analyzed_folder . "/" . $this->resource_id . "_warning_rows_" . date("Y-m-d") . ".tsv";
            $this->warning_fh = fopen($this->warning_file, 'w');
            fwrite($this->warning_fh, implode("\t", self::WARNING_ROWS_COLUMNS) . "\n");
        }
        $clean = fn($x) => str_replace(array("\t", "\r", "\n"), ' ', (string) $x);
        fwrite($this->warning_fh, implode("\t", array_map($clean, $row)) . "\n");
    }
    private function assoc_kept($rec)
    {   return $this->keep_undefined_aType !== '' || !self::is_undefined_aType(@$rec['associationType']); } // rule 4 (Dec 19, 2026: all kept for KEEP_UNDEFINED_ATYPE)
    private function log_kept_undefined_aType($rec)
    {   // (Dec 19, 2026) rule 4 exception (KEEP_UNDEFINED_ATYPE): the association is kept, and goes in the warning-rows report with the reason it would have been deleted for
        $why = self::why_undefined('Undefined aType', (string) @$rec['associationType']) . "; kept, not deleted (rule for this dataset: {$this->keep_undefined_aType})";
        @$this->warning_counts[$why]++;
        self::write_warning_row(array('association', @$rec['associationID'], @$rec['occurrenceID'], @$rec['associationType'], @$rec['targetOccurrenceID'], '', $why));
    }
    private function add_used_refs($rec, &$set)
    {   // the reference IDs a row uses: its referenceID and source (the whole source too, e.g. a URL with a '|' in it)
        foreach(array('referenceID', 'source') as $f) {
            $v = trim((string) @$rec[$f]); if($v === '') continue;
            if($f == 'source') $set[$v] = '';
            foreach(self::split_reference_ids($v) as $id) $set[$id] = '';
        }
    }
    private function is_undefined_aType($aType)
    {
        return substr($aType, 0, 4) == 'http' && !isset($this->eol_term_associations[$aType]);
    }
    private function progress_modulo($file)
    {   // Dec 4, 2026: a table of a million rows or more prints its progress every 100,000 rows, not every 20,000. Lines counted once per file.
        if(!isset($this->line_counts[$file])) {
            $n = 0;
            if($fh = @fopen($file, 'r')) {
                while(!feof($fh)) $n += substr_count((string) fread($fh, 8388608), "\n");
                fclose($fh);
            }
            $this->line_counts[$file] = $n;
        }
        return ($this->line_counts[$file] >= 1000000) ? 100000 : $this->modulo;
    }
    private function process_table($meta, $what, $class = false)
    {   echo "\nprocess_table analyze: [$what] [$meta->file_uri]...\n"; $i = 0;
        $modulo = self::progress_modulo($meta->file_uri);
        if(in_array($class, array('mof', 'occurrence', 'association'), true) && !isset($this->term_columns[$class]))
            $this->term_columns[$class] = self::term_named_columns($meta); // (Dec 21, 2026) rule 7b
        foreach (new FileIterator($meta->file_uri) as $line => $row) {
            $i++;
            if (($i % $modulo) == 0) echo "\n" . number_format($i) . " - ";
            if ($meta->ignore_header_lines && $i == 1) continue;
            if (!$row) continue;
            // $row = Functions::conv_to_utf8($row); //possibly to fix special chars. but from copied template
            $tmp = explode("\t", $row);
            $rec = array();
            $k = 0;
            foreach ($meta->fields as $field) {
                if (!$field['term']) continue;
                $rec[$field['term']] = $tmp[$k];
                $k++;
            } 
            $rec = Functions::shorten_record($rec);
            $rec = array_map('trim', $rec);
            if($class == 'taxon' && array_key_exists('referenceID', $rec)) { // (Nov 29, 2026) the taxon's referenceID column is removed, in every pass: taxa's references are not searched,
                if($what == 'write' && $rec['referenceID'] !== '') $this->taxon_refID_removed++; // and a reference used only by taxa is now unused, so it is trimmed from reference.tab
                unset($rec['referenceID']);
            }
            // print_r($rec); exit;
            /* copied template
            $rec = self::not_recongized_fields($rec); //remove not recognized fields
            */
            /*Array(
                [measurementID] => 40e92024f3639e4c9f800dbbc1accd00_42
                [occurrenceID] => be19b9235e7e85b6940de0a31f58bc16_42
                [measurementOfTaxon] => true
                [measurementType] => http://purl.org/obo/owlATOL_0001659
                [measurementValue] => 60.0
                [measurementUnit] => http://purl.obolibrary.org/obo/UO_0000015
                [statisticalMethod] => 
                [measurementMethod] => Standard length; the length of a fish, measured from the tip of the snout to the tip of the hypural bone, or of the fleshy part of the caudal peduncle (i.e., excluding the caudal fin).
                [measurementRemarks] => 
                [source] => http://www.fishbase.org/summary/SpeciesSummary.php?id=2
                [bibliographicCitation] => Froese, R. and D. Pauly. Editors. 2026.FishBase. World Wide Web electronic publication. www.fishbase.org, ( 02/2026 )
                [contributor] => https://www.fishbase.de/collaborators/CollaboratorSummary.php?id=2
                [referenceID] => 1c6aa37fd9a66304a0f3232fdb521710
            )*/
            //========================================================================================================= 
            if($what == 'collect') { // 1st pass: flag occurrences of records with undefined terms
                if($class == "mof") {
                    $oID = @$rec['occurrenceID'];
                    $mID = @$rec['measurementID'];
                    if($mID && ($pID = @$rec['parentMeasurementID'])) $this->child_parent[$mID] = $pID;
                    // Rule 8: row points to an occurrence that is not in the occurrence table: delete this row (and its descendants).
                    if($oID && $this->occ_exists !== false && !isset($this->occ_exists[$oID])) {
                        $this->missing_occ['rows']++;
                        $this->missing_occ['occurrenceIDs'][$oID] = '';
                        if($mID) $this->del_mID[$mID] = ''; // so its child rows are deleted too (rule 5)
                        continue;
                    }
                    if($problems = self::mof_problems($rec)) {
                        foreach($problems as $debug_key => $uri) @$this->problem_rows[$debug_key][$uri]++; // (Nov 30, 2026) rows per term, reported with the term
                        // Rules 1-3: delete only this row (trait, context or child row) and its descendants.
                        // Other MoF rows of the occurrence are kept, even when this row was context (e.g. sex, lifestage) for them.
                        if($mID) $this->del_mID[$mID] = '';
                        if($oID) $this->flag_oID[$oID] = '';
                    }
                }
                if($class == "association") {
                    /*Array(
                        [associationType] => http://purl.obolibrary.org/obo/RO_0002556
                        [measurementDeterminedBy] =>
                        [measurementMethod] =>
                        [measurementRemarks] =>
                        [bibliographicCitation] =>
                        [contributor] =>
                    )*/
                    $aType = @$rec['associationType'];
                    if(self::is_undefined_aType(@$rec['associationType']) && $this->keep_undefined_aType !== '') { // (Dec 19, 2026) rule 4 exception: kept, its occurrences too
                        @$this->problem_rows[self::KEPT_ATYPE_KEY][$rec['associationType']]++;
                    }
                    elseif(self::is_undefined_aType(@$rec['associationType'])) {
                        @$this->problem_rows['Undefined aType'][$rec['associationType']]++; // (Nov 30, 2026) rows per term
                        // flag its occurrences; they are deleted in the 2nd pass only if no kept MoF or kept association uses them
                        if($oID = @$rec['occurrenceID']) $this->flag_oID[$oID] = '';
                        if($tID = @$rec['targetOccurrenceID']) $this->flag_oID[$tID] = '';
                    }
                }
                continue;
            }
            //=========================================================================================================
            if($what == 'collect_used_refs') { // the references used by the rows that will be written (Nov 26-27, 2026)
                if($class == 'mof')         { if(!self::mof_kept($rec)) continue; if($oID = @$rec['occurrenceID']) $this->kept_oID[$oID] = ''; }
                if($class == 'association') { if(!self::assoc_kept($rec)) continue; if($oID = @$rec['occurrenceID']) $this->kept_oID[$oID] = ''; if($tID = @$rec['targetOccurrenceID']) $this->kept_oID[$tID] = ''; }
                if($class == 'occurrence' && !isset($this->kept_oID[(string) @$rec['occurrenceID']])) continue; // rule 6 deletes it
                self::add_used_refs($rec, $this->used_refs);
                if($class == 'other') self::add_used_refs($rec, $this->other_ext_refs);
                continue;
            }
            if($what == 'collect_mof_refs') {
                if($class == 'mof' && !self::mof_kept($rec)) continue; if($class == 'association' && !self::assoc_kept($rec)) continue; // (Nov 27, 2026) kept rows only
                if($class == 'occurrence' && !isset($this->kept_oID[(string) @$rec['occurrenceID']])) continue; // (Nov 29, 2026) rule 6 deletes it
                foreach(self::split_reference_ids((string) @$rec['referenceID']) as $id) $this->mof_refs[$id] = ''; continue; } // the references the MoF, associations and occurrences use
            if($what == 'collect_ref_text') { if((string) @$rec['identifier'] !== '' && isset($this->mof_refs[(string) $rec['identifier']]) && !isset($this->master_ids[(string) $rec['identifier']]) && FullReferenceSearchAPI::is_person_id((string) $rec['identifier']) === '') $this->ref_texts[] = (string) @$rec['full_reference']; continue; } // for the estimate: only those searched (a person's ID isn't, Nov 27, 2026)
            if($what == 'collect_ref') { self::lookup_reference_DOI($rec); continue; } // 0: references' DOIs
            if($what == 'collect_ref_ids') { if(($id = trim((string) @$rec['identifier'])) !== '') $this->ref_table_ids[$id] = ''; continue; } // (Dec 14, 2026) rule 9
            //=========================================================================================================
            if($what == 'collect_occ') { // 0: occurrenceIDs present in the occurrence table (rule 8)
                if($oID = @$rec['occurrenceID']) $this->occ_exists[$oID] = '';
                // (Dec 11, 2026) the occurrences that rule 7 will blank a value of (Dec 14: or keep with a warning): their MoF rows' measurementIDs go in the warning-rows report (log_blanked_row())
                if($oID) foreach(array_merge($this->blank_fields['occurrence'], array_keys($this->term_columns['occurrence'] ?? array())) as $field) { // (Dec 21, 2026) + rule 7b's columns
                    $val = trim((string) @$rec[$field]);
                    if(substr($val, 0, 4) == 'http' && !isset($this->eol_term_values[$val])) { $this->occ_to_blank[$oID] = array(); break; }
                }
                continue;
            }
            //=========================================================================================================
            if($what == 'write') { // 2nd pass
                $oID = @$rec['occurrenceID'];
                if($class == "mof") {
                    // Rule 8: skip rows pointing to an occurrence that is not in the occurrence table (re-checked here, so rows
                    // without measurementID are covered too).
                    // Skip the row that has an undefined term, and rows whose parent/ancestor measurement was deleted (rules 1-3); mof_kept().
                    if(!self::mof_kept($rec)) { self::log_deleted_row('mof', $rec); continue; } // (Nov 30, 2026) every deleted row, with its reason
                    if($w = self::mof_warnings($rec)) self::log_warning_row($rec, $w); // (Dec 6, 2026) kept, with a warning
                    // MoF is kept: its occurrence must be kept too.
                    if($oID) $this->used_oID[$oID] = '';
                    if($oID && isset($this->occ_to_blank[$oID]) && (string) @$rec['measurementID'] !== '') $this->occ_to_blank[$oID][] = $rec['measurementID']; // (Dec 11, 2026)
                }
                if($class == "association") {
                    // Skip only the association that has the undefined associationType.
                    if(!self::assoc_kept($rec)) { self::log_deleted_row('association', $rec); continue; } // (Nov 30, 2026)
                    if($this->keep_undefined_aType !== '' && self::is_undefined_aType(@$rec['associationType'])) self::log_kept_undefined_aType($rec); // (Dec 19, 2026)
                    // Association is kept: its occurrences must be kept too.
                    if($oID) $this->used_oID[$oID] = '';
                    if($tID = @$rec['targetOccurrenceID']) $this->used_oID[$tID] = '';
                }
                if($class == "occurrence") {
                    // Delete every orphaned occurrence: one that no kept MoF row or kept association uses.
                    if(!$oID || !isset($this->used_oID[$oID])) {
                        if($oID && isset($this->flag_oID[$oID])) $this->orphans['lost all its records']++;
                        else                                    $this->orphans['already orphaned in the source']++;
                        continue;
                    }
                }

                if($class == "reference") { // identifier -> its DOI_URL; of the references with the same DOI only the best is written (MERGE, rank_reference())
                    $old = (string) @$rec['identifier'];
                    if($old === '' || !isset($this->used_refs[$old])) continue; // (Nov 26, 2026) not used: removed from reference.tab
                    $new = self::new_ref_id($old); // its DOI_URL, or (Nov 27, 2026) with "supplied_name" the prefixed identifier
                    if(isset($this->ref_map[$old]) && $this->ref_best[$new]['id'] !== $old) { $this->ref_merged++; continue; }
                    if(isset($this->ref_written[$new])) { $this->ref_merged++; continue; } // the same identifier twice in the source
                    $this->ref_written[$new] = '';
                    $rec['identifier'] = $new;
                    if($new !== $old && !isset($this->ref_map[$old])) $this->ref_prefixed++;
                }
                if($class != "reference" && isset($rec['referenceID'])) $rec['referenceID'] = self::remove_dead_reference_ids($class, $rec); // (Dec 14, 2026) rule 9
                if(isset($rec['referenceID'])) $rec['referenceID'] = self::map_reference_ids($rec['referenceID']); // MoF, Association, Occurrence (Taxon's is removed, Nov 29, 2026)
                if($class != "reference" && isset($rec['source'])) $rec['source'] = self::map_source($rec['source']); // (Nov 27, 2026) a source that is a reference identifier
                if($class != "reference") self::add_used_refs($rec, $this->ref_uses_out); // (Nov 27, 2026) for the orphan check

                // Rule 7: blank URI values not in the terms list in the qualifier fields; $rec is modified before $o is populated below.
                foreach($this->blank_fields[$class] ?? array() as $field) {
                    $val = trim((string) @$rec[$field]);
                    if(substr($val, 0, 4) == 'http' && !isset($this->eol_term_values[$val])) {
                        if(($types = self::term_types($val)) !== '') { // (Dec 14, 2026) in the terms list as another type, e.g. metadata: kept, with a warning
                            @$this->kept_other_type["$class.$field"][$val]++;
                            self::log_blanked_row($class, $rec, $field, $val, $types);
                            continue;
                        }
                        @$this->blanked["$class.$field"][$val]++;
                        self::log_blanked_row($class, $rec, $field, $val); // (Dec 11, 2026) every blanked value, with its row, in the warning-rows report
                        $rec[$field] = '';
                    }
                }
                // (Dec 21, 2026) Rule 7b: a column named by a term URI (e.g. Q1759450): a URI value that isn't a value term is kept, with a warning
                foreach($this->term_columns[$class] ?? array() as $field => $col_uri) {
                    $val = trim((string) @$rec[$field]);
                    if($val === '') continue;
                    if(!isset($this->term_col_filled["$class.$field"])) $this->term_col_filled["$class.$field"] = array('uri' => $col_uri, 'records' => 0);
                    $this->term_col_filled["$class.$field"]['records']++;
                    if(substr($val, 0, 4) != 'http' || isset($this->eol_term_values[$val])) continue;
                    @$this->term_col_kept["$class.$field"][$val]++;
                    self::log_term_column_row($class, $rec, $field, $col_uri, $val);
                }

                /*
User Warning: Undefined property `basisOfRecord` on eol_schema\Occurrence as defined by `http://editors.eol.org/other_files/ontology/occurrence_extension.xml` in /var/www/html/eol_php8_code/vendor/eol_content_schema_v2/DarwinCoreExtensionBase.php on line 241
User Warning: Undefined property `physiologicalState` on eol_schema\Occurrence as defined by `http://editors.eol.org/other_files/ontology/occurrence_extension.xml` in /var/www/html/eol_php8_code/vendor/eol_content_schema_v2/DarwinCoreExtensionBase.php on line 241
User Warning: Undefined property `bodyPart` on eol_schema                
                */
                // Populate the output object only after validation, so changes to $rec are carried over.
                    if($class == "occurrence")      $o = new \eol_schema\Occurrence_specific();
                elseif($class == "mof")             $o = new \eol_schema\MeasurementOrFact_specific();
                elseif($class == "association")     $o = new \eol_schema\Association();
                elseif($class == "reference")       $o = new \eol_schema\Reference();
                elseif($class == "taxon")           $o = new \eol_schema\Taxon();
                else exit("\nUndefined class [$class]. Will terminate.\n");
                foreach(array_keys($rec) as $uri) {
                    $field = pathinfo($uri, PATHINFO_BASENAME);
                    $parts = explode("#", $field);
                    if($parts[0]) $field = $parts[0];
                    if(@$parts[1]) $field = $parts[1];
                    $o->$field = $rec[$uri];
                }
                $this->archive_builder->write_object_to_file($o);
            }
            //========================================================================================================= 

            // if($i >= 100) break; //dev only
        }
    }
}