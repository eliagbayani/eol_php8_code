<?php
namespace php_active_record;
/* Legacy DwCA process: maintenance of the legacy DwCA resources on Zenodo.
Library: lib/connectors/LegacyDwCAMaintenanceAPI.php -- downloads go to [CONTENT_RESOURCE_LOCAL_PATH]/Legacy_DwCA_files/
start Nov 18, 2026:
php process_legacy_dwca.php _ '{"task": "download_file_from_zenodo", "concept_id": "13318109", "supplied_name": "AmphibiaWeb"}'
php process_legacy_dwca.php _ '{"task": "download_file_from_zenodo", "concept_id": "13318109", "supplied_name": "AmphibiaWeb", "redownload_zip_file_YN": 1}'  //ask Zenodo for its latest version now
    - Downloads the files of Zenodo's latest version of the dataset, e.g. AmphibiaWeb ->
      Legacy_DwCA_files/13318109_AmphibiaWeb/input_files/Archive.zip (not extracted).
    - "supplied_name" names the folder: [concept_id]_[supplied_name] (letters, digits, _ and - only).
      Without it, the folder is [concept_id]_[abbreviated Zenodo title], e.g. 13318109_AmphibiaWeb_Amph_text_w_trai_base_on_Pens_Anno
      If Zenodo gives a zip archive of the record instead, it is saved as Legacy_DwCA_files/[concept_id].zip.
    - Downloads only if Zenodo's latest version differs from ours (Legacy_DwCA_files/[concept_id].record_id), or files are missing.
    - Zenodo's record info is cached 1 day; "redownload_zip_file_YN": 1 gets it fresh, so a new version is never missed.
php process_legacy_dwca.php _ '{"task": "download_file_from_zenodo", "concept_id": "13318109", "supplied_name": "AmphibiaWeb", "file_type": ".tar.gz"}'
    - Same, then saves the final version in CONTENT_RESOURCE_LOCAL_PATH as [concept_id]_[supplied_name][file_type], e.g. 13318109_AmphibiaWeb.tar.gz
    - "file_type": ".tar.gz" or ".zip". Zenodo's file is converted if it is the other type (e.g. Archive.zip -> .tar.gz; files at the top of the
      archive, Mac __MACOSX/ and ._ files left out), or copied as is if it is already that type.
    - Not redone if the final version is already newer than the downloaded file.

php process_legacy_dwca.php _ '{"task": "convert_dwca_to_new_input_files", "concept_id": "13318109", "supplied_name": "AmphibiaWeb"}'
php process_legacy_dwca.php _ '{"task": "convert_dwca_to_new_input_files", "source": "13318109_AmphibiaWeb_TB_1_0.tar.gz"}'
php process_legacy_dwca.php _ '{"task": "convert_dwca_to_new_input_files", "source": "FishBase_TraitBank_1_0.tar.gz"}'
    - (Dec 30, 2026) taxon.tsv keeps only the taxa the traits need (the Data Managers, ContentImport #54): the taxa with traits (association
      targets included), their whole ancestry path and accepted names, and the synonyms of every kept taxon. The report gives the counts.
    - "keep_all_taxa": 1 keeps every taxon of the DwCA, as before (for a dataset the Data Managers want whole):
php process_legacy_dwca.php _ '{"task": "convert_dwca_to_new_input_files", "source": "FishBase_TraitBank_1_0.tar.gz", "keep_all_taxa": 1}'
    - (Dec 31, 2026) "ancestry_in_hC": 1 (Brazilian Flora, WoRMS; Katja, ContentImport #54, Dec 30): the ancestry is in higherClassification only.
      No ancestor rows (kept: the taxa with traits, their accepted names, and the synonyms of every kept taxon), and taxon.tsv has no
      parentNameUsageID, kingdom, phylum, class, order, family or genus column. Placeholders ("incertae sedis", NA) are removed from
      higherClassification: step 1 keeps a group's "incertae sedis" only for step 3's name matching. Their step 1 must be task gen_hC_using_pID_and_ancestry
      (dwca_utility.php), which builds higherClassification from the parent chain and those columns:
php process_legacy_dwca.php _ '{"task": "convert_dwca_to_new_input_files", "source": "Brazilian_Flora_TraitBank_1_0.tar.gz", "ancestry_in_hC": 1}'
php process_legacy_dwca.php _ '{"task": "convert_dwca_to_new_input_files", "source": "WoRMS_TraitBank_1_0.tar.gz", "ancestry_in_hC": 1}'

(Dec 14, 2026) upload a converted legacy DwCA's taxon.tsv and trait.tsv (NOT source.tsv) to Zenodo, in the traitbank community:
php process_legacy_dwca.php _ '{"task": "upload_dwcaTraits_2Zenodo", "name": "FishBase", "folder": "FishBase_TraitBank"}'                //new record: a draft, for review
php process_legacy_dwca.php _ '{"task": "upload_dwcaTraits_2Zenodo", "name": "FishBase", "folder": "FishBase_TraitBank", "publish": 1}'  //publishes that draft (cannot be undone)
php process_legacy_dwca.php _ '{"task": "upload_dwcaTraits_2Zenodo", "concept_id": "xxx", "folder": "FishBase_TraitBank"}'              //new version of the record [+ "publish": 1]
php process_legacy_dwca.php _ '{"task": "upload_dwcaTraits_2Zenodo", "name": "FishBase", "folder": "FishBase_TraitBank", "dry_run": 1}'  //makes and checks the files, changes nothing on Zenodo
    - Files: TB_files_from_DwCA/[folder]/input_files/taxon.tsv and trait.tsv (Taxon.tsv and Traits.tsv in a folder converted before Dec 24, 2026).
      (Dec 24, 2026) Always uploaded gzipped, as taxon.tsv.gz and trait.tsv.gz (gzip -n -9), with checksums.sha256 of the unzipped files: the
      Data Managers' convention (every file on Zenodo gzipped; names lower case and singular). Was: gzipped only when a file was 40 MB or more.
    - Checks: 1. before uploading, each .gz unzips to the SHA-256 in checksums.sha256; 2. on the draft, each file's MD5 on Zenodo = ours;
      3. after publishing, the published record's MD5s = ours.
    - New record ("name"): title "[name] (TraitBank from DwCA)", keyword "TraitBank from DwCA", description "taxon.tsv and trait.tsv converted from
      the [name] DwCA." + a link to the source DwCA's record. Creators and license are copied from the source DwCA's Zenodo record:
      "source_concept_id", or the [name] row of update_resources/connectors/files/legacy_dwca_zenodo.tsv (in git; columns name, source_concept_id,
      creators ("Last, First; ..."), license (e.g. cc-by-4.0)); creators/license in that row win when given.
      (Dec 29, 2026) With neither "source_concept_id" nor one in that row: the record that the step 6.1 record is derived from (its isDerivedFrom,
      e.g. 13321077), once step 6.1's concept ID is saved. So a job's step 8 command needs no ID once its step 6.1 record is published.
      The source record's description (after ours) and its contributors (with affiliations, ORCIDs) are copied too.
    - (Dec 16, 2026) The description also says "This dataset is generated by EOL from [source]. Please don't edit it by hand; report any problems
      to EOL." ([source] = the name without a leading concept ID, e.g. FishBase, AmphibiaWeb). A new version of a record made before this
      ("concept_id") gets the line added if it doesn't have it.
    - The new draft is put in the traitbank community (as "Select a community" on the draft page). So "publish": 1 SUBMITS it to the community:
      it is published at once if our account may publish there without review (the community's review policy), otherwise when a curator
      accepts it. A rerun on an existing draft updates its metadata and community.
    - A draft's ID is saved in TB_files_from_DwCA/[folder].zenodo_draft_id; once published, the concept ID in TB_files_from_DwCA/[folder].zenodo_concept_id,
      and "name" is refused after that (use "concept_id"), so no second record is made. (Dec 21, 2026) Both are beside [folder], not in it (the convert
      empties [folder]; FishBase's was lost that way), and "name" is also refused when the traitbank community already has "[name] (TraitBank from DwCA)":
      its concept ID is then saved. E.g. FishBase: "concept_id": "25191432".
    - New version ("concept_id"): only of a record with the keyword "TraitBank from DwCA" (never the source DwCA's own record). First, our
      taxon.tsv/trait.tsv are compared with the latest version's checksums.sha256 (only that small file is downloaded): each is reported
      unchanged / CHANGED / new, and if nothing changed, nothing is gzipped or uploaded.
    - New version ("concept_id"): files of the latest version that aren't in this upload are removed (e.g. Taxon.tsv.gz and Traits.tsv.gz, now taxon.tsv.gz and trait.tsv.gz);
      nothing is uploaded if Zenodo already has these exact files.
    - (Dec 29, 2026) Linked to the step 6.1 record (below) once that one is published: its concept ID is read from
      TB_files_from_DwCA/[folder].pre_zenodo_concept_id, and the record gets a second related identifier (isDerivedFrom its concept DOI) and the
      line "Made from the transformed DwCA: https://doi.org/...". A new version ("concept_id") gets them too when it doesn't have them yet.

(Dec 29, 2026) Step 6.1: upload a legacy job's transformed DwCA, the .tar.gz that step 6 makes (higherClassification, eolIDs, analyze_MoF; what
step 7 converts), to Zenodo, in the community eol_for_traitbank (https://zenodo.org/communities/eol_for_traitbank/):
php process_legacy_dwca.php _ '{"task": "upload_pre_dwcaTraits_2Zenodo", "name": "Brazilian Flora", "source_file": "Brazilian_Flora_TraitBank_1_0.tar.gz",
                                "source_concept_id": "13321077"}'               //new record: a draft, for review
php process_legacy_dwca.php _ '{"task": "upload_pre_dwcaTraits_2Zenodo", "name": "Brazilian Flora", "source_file": "Brazilian_Flora_TraitBank_1_0.tar.gz",
                                "source_concept_id": "13321077", "publish": 1}' //publishes that draft (cannot be undone)
php process_legacy_dwca.php _ '{"task": "upload_pre_dwcaTraits_2Zenodo", "concept_id": "xxx", "source_file": "Brazilian_Flora_TraitBank_1_0.tar.gz"}'  //new version [+ "publish": 1]
    + "dry_run": 1 -> checks only, changes nothing on Zenodo
    - Works like step 8 (upload_dwcaTraits_2Zenodo) and uses its code. "source_file": the file name only, in CONTENT_RESOURCE_LOCAL_PATH, named
      as for step 7's "source" ([name].tar.gz, [name]_TraitBank_1_0.tar.gz or [name]_TB_1_0.tar.gz).
    - Uploaded as is, under its own name: it is compressed already, so it isn't gzipped again and has no checksums.sha256.
      Checks: 1. before uploading, "gzip -t" passes and the archive lists a meta.xml (a whole DwCA); 2. and 3. Zenodo's MD5s, as step 8.
    - New record ("name"): title "[name] (DwCA for TraitBank)", keyword "DwCA for TraitBank", in the eol_for_traitbank community. Creators,
      license, contributors and "About the source DwCA" from the source DwCA's Zenodo record ("source_concept_id", or the [name] row of
      files/legacy_dwca_zenodo.tsv), with isDerivedFrom its DOI, as step 8.
    - The community reviews all submissions, so "publish": 1 SUBMITS the draft; it is published when a curator (its owner) accepts it on Zenodo.
      A later run notices that, and saves the concept ID.
    - Saved beside step 8's files, under the folder name steps 7 and 8 use: TB_files_from_DwCA/[folder].pre_zenodo_draft_id, then
      TB_files_from_DwCA/[folder].pre_zenodo_concept_id, e.g. Brazilian_Flora_TraitBank_1_0.tar.gz -> Brazilian_Flora_TraitBank.pre_zenodo_concept_id.
      "name" is refused once there is a concept ID, or when the community already has "[name] (DwCA for TraitBank)" (use "concept_id").
    - New version ("concept_id"): only of a record with the keyword "DwCA for TraitBank", never the source DwCA's own record (e.g. 13321077).
      The latest version's other files are removed from it; nothing is uploaded if Zenodo already has this exact file.

(Dec 21, 2026) upload a Data Managers' dataset's processed files (TB_files/[folder]/input_files/taxon.tsv, trait.tsv, and occurrence.tsv when there),
made by its job in "03 Generate TB Files", as a NEW VERSION OF THAT SAME DATASET (concept ID = the folder's number, e.g. 23072529):
php process_legacy_dwca.php _ '{"task": "upload_DMTraits_2Zenodo", "name": "Algae", "folder": "23072529_Algae_TraitBank"}'               //a draft, for review
php process_legacy_dwca.php _ '{"task": "upload_DMTraits_2Zenodo", "name": "Algae", "folder": "23072529_Algae_TraitBank", "publish": 1}'  //publishes that draft (not uploaded again; cannot be undone)
php process_legacy_dwca.php _ '{"task": "upload_DMTraits_2Zenodo", "name": "Algae", "folder": "23072529_Algae_TraitBank", "dry_run": 1}'  //makes and checks the files, changes nothing on Zenodo
    - (Dec 27, 2026) "source_record", the version our files were made from (e.g. "source_record": 25298042), is optional. Left out, it is read from
      TB_files/[concept].processed_record_id, which generate_TB_files.php writes at the end of each successful run: the job's step 8 then needs no
      edit when the Data Managers publish a new version. Given, it must be that version too (check 1 below).
    - The loop (the Data Managers' plan): they publish a version -> we process it and publish the result as a new version, signed at the bottom of
      its description "-(auto uploaded by TraitBank Maintenance MM-DD-YYYY, record N)-" (N = that version) -> Katja or a Data Manager may publish a
      newer version (e.g. an improved taxon.tsv) -> its latest version isn't ours (ZenodoTraitBankAPI::version_is_ours(): the last "auto uploaded by"
      line must be ours AND name the latest record) -> we process it again -> ... Our version holds only our files: the latest version's other
      files (e.g. taxon.tsv, traits.tsv) are removed from it, so a download never has both the Data Managers' files and ours.
    - Stops, nothing uploaded, unless: the folder's number is a Data Managers' dataset (not Sources/Terms/Hierarchy, not "TraitBank from DwCA");
      "name" is its title on Zenodo; the latest version isn't ours already ("Nothing to do"; if it is our saved draft, published on Zenodo by hand,
      the run finishes it: local copy and stamps).
    - (Dec 21, 2026) Pre-upload check, before anything is made or uploaded (also in a dry run): has the latest version been processed? Printed
      OK / NO each; any NO stops the run with what to do:
        1. "source_record" (given, or read from TB_files/[concept].processed_record_id) is Zenodo's latest version
        2. our raw copy is that version (TB_files/[concept].record_id)
        3. its files are there, with Zenodo's MD5s
        4. our processed files were made from it (TB_files/[concept].processed_record_id, written by generate_TB_files.php at the end of a successful run)
        5. taxon.tsv and trait.tsv (and occurrence.tsv) are there, with data rows
        6. they are from a finished run: not written after that stamp (a run going on, or one that stopped in step 7), not before the raw download
    - Description: kept as copied from the latest version, without our lines from an earlier processed version; then, before the "auto uploaded by" lines:
        ————————————————————————————————————————     (Dec 21, 2026: a separator line, 40 em dashes, as in FishBase's description)
        taxon.tsv and trait.tsv converted from record: 25298042.
        Source record: https://zenodo.org/records/25298042
      (+ "How to open the files"), and the signature at the bottom. (Dec 24, 2026) Always gzipped, as taxon.tsv.gz, trait.tsv.gz (and
      occurrence.tsv.gz), with checksums.sha256 (was: only when a file was 40 MB or more). Checks 1-3: as upload_dwcaTraits_2Zenodo.
    - The draft's ID is saved in TB_files/[concept].zenodo_draft_id (outside [folder], which the job empties). After publishing, our local copy of the
      dataset becomes the new version (downloaded; a .gz is unzipped) and TB_files/[concept].processed_record_id = it: the dataset is "up to date".
    - Which datasets need what: php generate_csv_new_model.php _ '{"task": "check_processed_TraitBank_datasets"}' (also a button in References Maintenance).

(Dec 3, 2026) FishBase's stray '0' where the year should be ("Trewavas, E.0 Tilapiine ..."), removed from the citations of fishbase.tar.gz (reference.tab):
php process_legacy_dwca.php _ '{"task": "remove_fishbase_year_zero", "source": "fishbase.tar.gz"}'              //preview: counts and examples, changes nothing
php process_legacy_dwca.php _ '{"task": "remove_fishbase_year_zero", "source": "fishbase.tar.gz", "apply": 1}'  //fixes it; backup: fishbase.tar.gz.bak_YYYYmmdd
    - (Dec 1, 2026) the citation for the MoF's source values: update_resources/connectors/files/legacy_dwca_source_citations.tsv (in git), columns
      name, source_citation; one row per dataset, name = the convert's [name] (the output folder's [name]_TraitBank), e.g. 13318109_AmphibiaWeb or FishBase.
      (Jan 2, 2027) An optional 3rd column, based_from: where the citation comes from, for people only. This file is the only copy (the one in
      unmappable_reference_identifiers/source_citations/ is removed); on GitHub: eliagbayani/eol_php8_code, the same path.
      With a row, every value of the MoF's source column ("|"-separated parts) also goes into source.tsv, once, as identifier, with that citation.
      In the citation, "DD MMM YYYY" becomes the run date (e.g. 1 Dec 2026), "MM/YYYY" the month/year (e.g. 12/2026), any other "YYYY" the year.
      A source value that is already a reference keeps its reference citation. taxon.tsv's source isn't included. They count as /source in Table 1.
      Without a row, only the source values that are reference identifiers are in source.tsv; the report says how many others there are.
      It isn't a command-line parameter: "source_citation" on the command line is an ERROR.
    - (Dec 15, 2026) AmphibiaWeb only (no other dataset): each taxon's source in taxon.tsv is https://amphibiaweb.org/species/{taxonID}
      (e.g. https://amphibiaweb.org/species/1822), not the DwCA's furtherInformationURL (e.g. http://amphibiaweb.org/cgi/amphib_query?
      where-genus=Vitreorana&where-species=parvula&account=amphibiaweb); trait.tsv's source values that are a taxon's furtherInformationURL get that
      taxon's new URL, and so do source.tsv and new_to_be_added_to_master. See LegacyDwCAMaintenanceAPI::AMPHIBIAWEB_SOURCE_URL.
    - (Dec 18, 2026) TreatmentBank only (no other dataset): each trait's referenceID is its article, from bibliographicCitation: https://doi.org/[DOI]
      (the DOI after "DOI:", else one in a link), or TreatmentB_[md5 of the citation] when it has no DOI; source stays the Plazi treatment page.
      source.tsv: each Plazi page, cited "Treatment for [scientificName] extracted from [bibliographicCitation]", and each article, cited
      [bibliographicCitation]. Then bibliographicCitation is left out of trait.tsv (its text is in source.tsv). See LegacyDwCAMaintenanceAPI::TREATMENTBANK_NAME.
    - (Dec 28, 2026) Brazilian Flora only: bibliographicCitation is left out of trait.tsv too. Its text was the same on every row (the dataset's
      citation), and source.tsv cites each trait's source (its reflora page) with the row [Brazilian_Flora] of legacy_dwca_source_citations.tsv,
      GBIF's citation for the dataset (the Data Managers, ContentImport #65: the references are dropped). Without that row the column is kept,
      with a WARNING. See LegacyDwCAMaintenanceAPI::BRAZILIAN_FLORA_NAME.
    - (Dec 19, 2026) Last step, every dataset: a column that is blank in every row is removed from taxon.tsv and trait.tsv (e.g. GloBI's sex,
      lifeStage, locality, ...), and listed in the convert report under "Columns removed: empty in every row". source.tsv keeps its 2 columns.
    - (Dec 1, 2026) new_to_be_added_to_master: the source.tsv rows not in the master sources.tsv (Table 1's "new, to be added to master"),
      as identifier + citation, in TB_files_from_DwCA/[name]_TraitBank/debug/[concept_id]_new_to_be_added_to_master_[date].tsv, or without "concept_id", the word before the
      first "_" of "source": FishBase_TraitBank_1_0.tar.gz -> FishBase_new_to_be_added_to_master_[date].tsv.
      (Dec 10, 2026) the date is in its name (was undated), and each run also writes a compressed copy: FishBase_new_to_be_added_to_master_[date].tsv.gz
      (Dec 14, 2026: .gz, was .zip). (Dec 14, 2026) written only when a row is new; with none, no file, and the older dated ones are deleted.
    - The first two are the same: "source" is the input file's name in CONTENT_RESOURCE_LOCAL_PATH (no folder); the output folder and the report
      are named from it. If "source" and "concept_id"/"supplied_name" are both given, they must name the same file.
    - (Nov 28, 2026) "source" alone is enough, and can be any legacy DwCA [name].tar.gz (letters, digits, _ and -): "concept_id" and
      "supplied_name" are only used to name the input ([concept_id]_[supplied_name]_TB_1_0.tar.gz), the output folder and the report.
      The name used is the file name without .tar.gz and a trailing _TB_1_0 or _TraitBank_1_0, e.g. FishBase_TraitBank_1_0.tar.gz ->
      TB_files_from_DwCA/FishBase_TraitBank/input_files/ and TB_files_from_DwCA/FishBase_TraitBank/debug/FishBase_convert_debug_[date].txt.
    - Converts a legacy DwCA into TraitBank input files, the same kind as the Zenodo TraitBank datasets' input_files
      (e.g. TB_files/22943466_Sexual_Syst_and_Char_TraitBank/input_files/):
      input:  CONTENT_RESOURCE_LOCAL_PATH/[concept_id]_[supplied_name]_TB_1_0.tar.gz            e.g. 13318109_AmphibiaWeb_TB_1_0.tar.gz
      output: CONTENT_RESOURCE_LOCAL_PATH/TB_files_from_DwCA/[concept_id]_[supplied_name]_TraitBank/input_files/taxon.tsv, trait.tsv and source.tsv
      report: CONTENT_RESOURCE_LOCAL_PATH/TB_files_from_DwCA/[concept_id]_[supplied_name]_TraitBank/debug/[concept_id]_[supplied_name]_convert_debug_[date].txt
      (Dec 10, 2026) all 3 reports (convert_debug, convert_associations_not_written, new_to_be_added_to_master) are in the dataset's debug/ (was the TB_files_from_DwCA/ root).
      The output folder is made fresh each run (its debug/ and neo4j_analyzed/ are kept); nothing is left behind if the run terminates.
    - The report starts with the rows in each file of the legacy DwCA (MoF: traits and child rows) and what is done with each file.
    - taxon.tsv = the taxon table:
      - EOLid is renamed taxonKey.
      - Required columns: taxonID, scientificName, taxonKey (or EOLid) and taxonMap. taxonID and scientificName may never be blank;
        taxonKey and taxonMap may. Terminates with the reason if a column is missing, a taxonID or scientificName is blank,
        or the table has both EOLid and taxonKey. A duplicate taxonID: only its first row is written (reported).
      - Columns: taxonID, canonicalName, scientificName, parentNameUsageID, taxonKey, taxonMap, taxonRank, kingdom, phylum, class, order,
        family, superfamily, genus, higherClassification, taxonRemarks, source (those present), then any other column.
      - furtherInformationURL goes into source: appended with "|" if source already has a value; pipe-separated values are unique (reported).
      - higherClassification: no "|" at its start or end ('Animalia|Chordata|...|Ranidae|' -> 'Animalia|Chordata|...|Ranidae').
      - taxonRemarks: match_taxa_2DH's notes are removed (e.g. 'Trait: [ IndexGroup:[Tetrapoda] - IndexHC:[...] ]', 'No canonical match');
        other remarks are kept. If no remark is left in any row, the column is left out (reported).
      - referenceID (Nov 29, 2026): left out. A taxon's references are not Sources (none of the 21 Zenodo TraitBank datasets has a
        referenceID in its taxon file), so they don't go into source.tsv either. Reported: how many rows and distinct IDs it had.
    - trait.tsv = the MoF table (measurement_or_fact_specific.tab or measurement_or_fact.tab):
      - one row per MoF row without a parentMeasurementID (traits, and context rows, i.e. measurementOfTaxon not true);
        occurrenceID, measurementOfTaxon and parentMeasurementID aren't carried over.
      - taxonID, scientificName and taxonKey added, via occurrenceID -> the occurrence's taxonID -> Taxon. A MoF row whose occurrence or
        taxon isn't found is left out (reported).
      - child rows (with a parentMeasurementID) become columns of their parent trait: column = the measurementType's short name, value =
        measurementValue, e.g. measurementType http://purl.org/dc/terms/lifeStage -> column "lifeStage". A grandchild goes to the trait
        at the top of its chain. If the column already exists (e.g. MoF's own lifeStage column), the values are joined with "|", unique.
        Child records listed in $GLOBALS['excluded_metadata_as_columns'] (top of LegacyDwCAMaintenanceAPI.php) aren't made into columns.
      - occurrence columns other than occurrenceID and taxonID (e.g. sex, lifeStage) are added to each trait of that occurrence, the same way.
        An occurrence table with only occurrenceID and taxonID adds nothing (still used to find each trait's taxon).
      - referenceID: multiple IDs joined with ";" are joined with "|" instead, unique. The ";" of old-style DOIs stays (e.g. ...2.0.CO;2).
      - Contributors (Nov 27, 2026, the Data Managers' plan: contributors are Sources, like references): there is no contributor column any more.
        Each contributor ID (the MoF's contributor column and its child rows of type http://purl.org/dc/terms/contributor) is:
        - kept, if it is a real, unique person ID: an ORCID (https://orcid.org/0000-0001-7209-9271), a FishBase collaborator page
          (http://www.fishbase.us/collaborators/CollaboratorSummary.php?id=7) or a WoRMS person page
          (https://www.marinespecies.org/imis.php?module=person&persid=26517) -> added to referenceID ("|"-separated, unique);
          its name (the Terms master's name for that URI, else the DwCA agent table's term_name for that term_homepage) is its citation:
          written to source.tsv. (Nov 28, 2026) The master sources.tsv is NOT changed by this task: it is only compared, and the report
          lists the contributors new to it (to be added later, like any other new source). A kept ID with no name stays in referenceID only,
          so References Maintenance lists it as unmappable. Contributors are never merged: each ID gets its own row.
        - left out, not carried forward: anything else, e.g. a made-up EOL URI (http://eol.org/schema/terms/Amphibiaweb_Zheng_Oong) or a hash.
        Reported: values read, IDs kept and left out (by kind, with examples), already in the master, new to it, with no name.
      - Columns: measurementID, taxonID, scientificName, taxonKey, the other MoF columns, the new columns, then source and referenceID.
    - source.tsv (Sources.tsv before Dec 24, 2026; References.tsv before that) = the reference table (reference.tab): identifier, citation, as the master sources
      (TB_files/22776838_Sources/input_files/sources.tsv), only the references used as referenceID in trait.tsv (Nov 29, 2026:
      never a taxon's referenceID), or in a source column of trait.tsv or taxon.tsv; then the contributors kept.
      Reported: referenceIDs not in the reference table, and how many are already in the master sources.tsv (same or different citation).
      source.tsv summary (Nov 28, 2026), on screen and at the end of the report:
        Table 1: source.tsv rows by type (/source, /referenceID, /contributor): already in the master / new, to be added to the master / total
        Table 2: the new /referenceID rows: with DOI / without DOI / total
        Table 3: the contributor IDs: kept: person ID / discarded: made-up EOL URI or hash / discarded: other / total (labels since Dec 31, 2026)
    - New columns: columns of taxon.tsv / trait.tsv not in $GLOBALS['taxon_columns'] / ['trait_columns'] (top of LegacyDwCAMaintenanceAPI.php,
      the columns of the 21 Zenodo TraitBank datasets) are kept, and listed on screen and in the report.
    - Columns in a file's header row that aren't in meta.xml are read too (reported). The association table isn't used.
*/
include_once(dirname(__FILE__) . "/../../config/environment.php");
// /* during development
ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);
$GLOBALS['ENV_DEBUG'] = true; //set to true during development
// */
ini_set('memory_limit','8096M');
$timestart = time_elapsed();
// print_r($argv);
$params['jenkins_or_cron'] = @$argv[1]; //not needed here
$param                     = json_decode((string)@$argv[2], true); //print_r($param); exit;
if(!is_array($param) || empty($param['task'])) {
    echo "\nERROR: the parameters aren't valid JSON with a \"task\". Got: [" . @$argv[2] . "]";
    echo "\nPut the JSON in single quotes, e.g. php process_legacy_dwca.php _ '{\"task\": \"...\"}'";
    echo "\nTo use a shell variable, close the quotes around it: '{\"task\": \"...\", \"file\": \"'\"\$file\"'\"}'\n";
    exit(1);
}

require_library('connectors/ZenodoTraitBankAPI');
require_library('connectors/GenerateTB_Files_Functions');
require_library('connectors/FullReferenceSearchAPI'); // remove_fishbase_year_zero: FullReferenceSearchAPI::fishbase_year_zero_fix()
require_library('connectors/LegacyDwCAMaintenanceAPI');
$func = new LegacyDwCAMaintenanceAPI($param);
$func->start();
?>