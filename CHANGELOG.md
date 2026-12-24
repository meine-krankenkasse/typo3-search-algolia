# 2.2.0

## BREAKING

- GH-116: Queue all pages again after the update. The page content changes, and text of workspace drafts can already be in the index
- GH-116: Where `excludeColPos` is set, the text of an inline child element in one of these columns can be part of the page content again, because it is taken along with the element that holds it. A listener of the new event `BeforeInlineChildrenFollowedEvent` keeps such children out, see the section "Inline child elements" of the manual
- GH-116: The constructor of `UpdateAssembledPageDocumentEventListener` takes a `PageContentElementResolverInterface` instead of the `ContentRepositoryInterface`
- GH-142: The parameter `$equals` of `RecordRepositoryInterface::findUidsWhere()` also takes strings, so every implementation of the interface has to accept them

## FIX

- GH-116: Leave workspace versions of content elements out of the page content
- GH-142: Find children that name their parent table when a record is deleted or a content element is moved. Documents that an earlier deletion left behind stay until the index is cleared and built again

## Contributors

- Rico Sonntag

# 2.1.0

## BREAKING

- WEB-1588: The page document no longer carries the `categories` field. Derive the categories with `CategoryLookupInterface::findAssignedToRecord()` and a field name
- WEB-1588: `CategoryLookupInterface::findAssignedToRecord()` takes an optional field name as its last parameter, so every implementation of the interface has to add it
- WEB-1588: The constructor of `UpdateAssembledPageDocumentEventListener` no longer takes a `CategoryLookupInterface` argument
- WEB-1588: The queue worker reads the TypoScript of the first website. The file fallback and `CliFallbackTypoScriptUnreadableException` are removed, `TypoScriptService` is a readonly class that no longer implements `LoggerAwareInterface`, and its constructor takes only the configuration manager
- WEB-1588: Add `TypoScriptServiceInterface::getExcludedColPos()` and give `ContentRepositoryInterface::findAllByPid()` the fourth parameter `$excludeColPos`, so every implementation of these interfaces has to follow
- WEB-1588: `ContentExtractor` can no longer be instantiated, its constructor is private. Call its static methods
- WEB-1588: The constructor of `DataHandlerHook` takes a `CategoryRecordRequeuerInterface`, and the constructor of `UpdateAssembledFileDocumentEventListener` takes the optional content size limit
- WEB-1588: The tables of the search engines and of the indexing services drop `transOrigPointerField` (the column `l10n_parent`), the version setting and `hideTable` from their TCA, remove the unused fields `starttime` and `endtime`, and no longer define the standard columns that TYPO3 derives from their TCA `ctrl` section. Run the database comparison on update
- WEB-1587: Remove `BeforeFileDeletedEventListener`, `AfterFileDeletedEventListener` now registers both events. Check the listener ids in `Configuration/Services.yaml` before overriding them
- WEB-1587: Replace `SearchEngineInterface::documentDelete()` and `deleteFromIndex()` by `documentDeleteMany()` and `deleteManyFromIndex()`
- WEB-1587: `RecordHandlerInterface` replaces `updateRecordInQueue()` by `updateRecordsInQueue()`, `deleteRecord()` by `removeRecords()` and `deleteRecords()` by `removeRecordsFromTargets()`, adds `resolveIndexerTargets()` and gives `processContentElementsOfPage()` the optional third parameter `$contentElementUids`
- WEB-1587: `IndexerInterface::enqueueMultiple()` is replaced by `enqueueEligible()`, which returns an array
- WEB-1587: Add `PageRepositoryInterface::hasPageRecord()` and `getDescendantPageIds()`, so every implementation of the interface has to follow
- WEB-1587: Add `findTranslationUids()`, `findUidsByPids()`, `findUidsByPidAndLanguage()`, `findExistingUids()`, `findUidsWhere()` and `findDependentUids()` to `RecordRepositoryInterface`, so every implementation of the interface has to follow
- WEB-1587: `DataHandlerRecordDeleteEvent` no longer means that the record is deleted, because DataHandler may still refuse the command, and it is also dispatched when a workspace delete is published. It now extends `AbstractDataHandlerRecordEvent`, and a listener that has to react to a record that was really deleted has to listen to the new `DataHandlerRecordDeletedEvent`. The new `DataHandlerRecordDeleteRefusedEvent` announces a refused delete, and `DataHandlerRecordUpdateEvent` takes the optional argument `$isNew`
- WEB-1587: `DataHandlerRecordMoveEvent::getTargetPid()` returns the stored parent page of the moved record and no longer the command value, which is negative when the record is placed after another record. The event is also dispatched for a move that DataHandler declines afterwards
- WEB-1587: The constructors of `EnqueueOneController`, `RecordHandler`, `RecordMoveEventListener` and `AfterRecordPublishedEventListener` take further arguments

## MISC

- WEB-1588: Read the TypoScript of the first website in the queue worker, so the field mapping, the allowed file extensions and the `excludeColPos` option of the website apply when records are indexed from the command line
- WEB-1588: Add the TypoScript option `excludeColPos` to leave the content elements of the given columns out of the page's full-text content
- WEB-1588: Shorten the text extracted from a PDF to stay within the record size limit of the search engine, and remove lines that repeat on most pages first
- WEB-1588: Log a record that the search engine rejects as too big and remove it from the queue instead of failing on every run
- WEB-1588: Require the mbstring extension
- WEB-1588: Queue the records of a system category and of its subcategories again when the category is saved or deleted, and add an event to collect further records
- WEB-1588: Rename the label ids `index_queue.table.column.indexingServices` to `index_queue.table.column.indexingService` and `index_queue.indexingServicess.available` to `index_queue.indexingServices.available`, so a site package that overrides them has to follow
- WEB-1588: Repair the CI checks of the TYPO3-13 line
- WEB-1587: Remove the documents of records that were deleted, hidden, moved or are no longer accepted by an indexing service
- WEB-1587: Leave pages of type recycler and files in recycler folders out of the index
- WEB-1587: Skip a record that is already queued for the same table, record and indexing service instead of failing the whole queue operation, so `IndexerInterface::enqueueOne()` returns 1 for a record that is already queued, `QueueItemRepository::insert()` returns 0 for it and `QueueItemRepository::bulkInsert()` returns the number of rows that were added
- WEB-1587: Leave content elements of hidden pages, pages excluded from the search and pages outside their publication window out of the queue
- WEB-1587: Decide the subtree of a moved or saved page again with the indexing services of the site it belongs to
- WEB-1587: Handle the publish of a workspace delete or move like the command itself
- WEB-1587: Remove the documents of a deleted page together with its subpages, content elements, translations and inline children
- WEB-1587: Remove documents in blocks and stop after repeated failures of the search engine
- WEB-1587: Check the same permissions for queueing a single file as the context menu entry does
- WEB-1587: Live records of workspace-enabled tables no longer count as drafts when the workspaces extension is loaded
- GH-51: Tidy comments and unit tests after the port series

## Contributors

- Rico Sonntag

# 2.0.1

## MISC

- WEB-1567: Replace the Markdown documentation with sources in the TYPO3 documentation format, so the manual is rendered on docs.typo3.org and linked from the TER listing. The README links the manual and lists the extension versions per TYPO3 version.

## Contributors

- Rico Sonntag

# 2.0.0

## BREAKING

- WEB-1351: Require TYPO3 v13.4
- WEB-1351: Drop TYPO3 v12.4 support
- WEB-1351: Rename EventListener\Resource\AfterFileDeletedEventListener to BeforeFileDeletedEventListener
- WEB-1351: The renamed listener now listens on BeforeFileDeletedEvent instead of AfterFileDeletedEvent
- WEB-1351: Update any XClass/Services.yaml override that references the old listener class name

## MISC

- WEB-1351: Port extension to TYPO3 v13.4
- WEB-1351: Support PHP 8.5
- WEB-1351: Fix file upload never getting auto-enqueued for indexing
- WEB-1351: Fix deleted files never being removed from the search index
- WEB-1351: Favor under-inclusion on file deletion
- WEB-1351: A failed deletion or a recycler folder can now remove a still-recoverable file's document from the index
- WEB-1351: Fix wrong template path in shared errorAction()
- WEB-1351: Fix wrong allowed table in l10n_parent TCA config
- WEB-1351: Remove dead/colliding Bootstrap classes from the Queue form
- WEB-1351: Fix XLIFF CDATA whitespace regression in the queue statistics label
- WEB-1351: Gracefully degrade TypoScript config lookup outside a request context
- WEB-1351: Resolve TypoScript field mapping in CLI context instead of degrading silently
- WEB-1351: Add mutation testing with Infection
- WEB-1351: Add architecture tests with phpat
- WEB-1351: Add copy/paste detection with jscpd
- WEB-1351: Upgrade base php-cs-fixer ruleset from @PER-CS2x0 to @PER-CS3x0

## Contributors

- Rico Sonntag

# 1.3.4

## MISC

- WEB-1469: Update author contact address to digital@meine-krankenkasse.de

## Contributors

- Rico Sonntag

# 1.3.3

## MISC

- WEB-1469: Update author/company metadata to mkk – meine krankenkasse

## Contributors

- Rico Sonntag

# 1.3.2

## MISC

- WEB-1469: Relicense to GPL-3.0-or-later
- WEB-1469: Prepare and publish first release to the TYPO3 Extension Repository

## Contributors

- Rico Sonntag

# 1.3.1

## MISC

- f333b2a WEB-1410: Sanitize invalid UTF-8 in PDF content

## Contributors

- Rico Sonntag

# 1.3.0

## MISC

- 2bf6c34 Fix ci.yml
- 817a784 Fix risky tests
- 18db66b Update CI pipeline, add coverage command to functional tests
- ba02749 Update unit/functional test configuration
- ec32de5 Add functional and unit tests
- 24b47e4 Extract interfaces for SearchClient and QueueStatusService
- ed7752d Add interfaces for easier mocking classes during tests
- 8b37442 Update DEV tools

## Contributors

- Rico Sonntag

# 1.2.4

## MISC

- df3af7f WEB-1381: Fix minor phpstan issue

## Contributors

- Rico Sonntag

# 1.2.3

## MISC

- d55df05 WEB-1381: Add Interface for category repository
- 476f8e6 WEB-1381: Add method to query single category record by UID

## Contributors

- Rico Sonntag

# 1.2.2

## MISC

- 0272609 Fix minor rector issue

## Contributors

- Rico Sonntag

# 1.2.1

## MISC

- dce62c1 WEB-1394: Use PHP84 polyfill for array_any

## Contributors

- Rico Sonntag

# 1.2.0

## MISC

- 95b0253 WEB-1394: Avoid duplicate code
- e28d190 WEB-1394: Rework file indexing
- 58cad5c WEB-1394: Apply rector rules
- 0944581 WEB-1394: Add detail view of enqueued items
- 769dc3d WEB-1394: Fix context menu queue provider to respect fileindexer configuration
- 8264fdf Correct file indexer icon
- 788802e Update dev tool configuration

## Contributors

- Rico Sonntag

# 1.1.0

## MISC

- a9e256c WEB-1366: Update subpages only if parent pages gets hidden and child pages should be processed "extendToSubpages"
- 4ddce00 WEB-1366: Add workspace handling

## Contributors

- Rico Sonntag

# 1.0.2

## MISC

- 1e33ca7 Remove deprecated variable "PHP_CS_FIXER_IGNORE_ENV"
- 8512977 Fix typo

## Contributors

- Rico Sonntag

# 1.0.1

## MISC

- 436635a Add identifiers to each event listener
- e3873c4 Update CategoryRepository to return whole record instead of just uid and title

## Contributors

- Rico Sonntag

# 1.0.0

## MISC

- 415ee44 Fix Rector complaining about the use of Stringable
- 62be7be Make DocumentBuilder skip unsupported field records
- 0f89dfd Add page categories
- 4d30480 Move querying field mapping into separate method
- 780f133 Add fractor dev tool
- 9e149f1 Update README
- ec4f254 Improve exception handling and possible null pointer
- 8ca4668 Update documentation
- 4c754c9 Add configuration for indexable content elements
- 4e1aa0c Prevent "json_encode error: Malformed UTF-8 characters, possibly incorrectly encoded"
- 17eeea9 Handle disable/enable of pages with their subpages
- 6401d36 Exclude hidden pages (incl. subpages) if putting all pages into queue
- 114a538 Do not index images and ignore encrypted content in PDF
- f0e7adc Move record event listeners
- 37a91bb Move TypoScript related methods into single class to avoid duplicate code
- d5dfe0d Update README
- 90b0a43 Update language labels
- 3e436fb Add PHP requirement
- 50fc811 WEB-1242: Add PDF parsing
- 10087d0 WEB-1242: Handle file operations with queue and index
- 5749c1f WEB-1242: Add base file indexer
- 93de5b1 WEB-1243: Handle record undelete
- fa9a9c3 WEB-1243: Handle record movement
- 50f72f9 WEB-1243: Add button the clear queue entries from backend
- 65beb74 WEB-1243: Consolidate update/delete handling
- 55908cd WEB-1243: Handle r#ecord deletion (CE) and page updates
- 3d1d0d7 Check for valid search engine configuration
- 80e4a14 WEB-1243: Process content elements
- c786d85 WEB-1243: Handle record deletion (pages)
- 6601f74 WEB-1243: Replace method to query all page IDs recursively
- ead7119 WEB-1243: CRUD processing of record
- 4b15cd0 Add possibility to clear an index in admin module
- a405ba3 Add button to directly create a new indexing service
- 67990f8 Prevent exception if database is not set up correctly
- 1480383 Filter pages by doktype
- fe99362 Rework internal classes
- 9ae4ad5 WEB-1239: Indexing
- c3acde3 WEB-1239: Move methods in repository
- fb2b33a WEB-1239: Rework indexer registry, improve scheduler task
- cf97b3c WEB-1239: Add some queue statistics
- 531b5bf WEB-1239: Add base module structure
- 8ace781 WEB-1237: Use extbase controllers and routes
- e03e104 WEB-1237: Add admin/queue backend modules
- 6900894 WEB-1235: Add "algolia/algoliasearch-client-php" package
- 4c6650b WEB-1237: Add base backend module structure
- c8e9a0d WEB-1236: Add github CI configuration
- 4d1f176 WEB-1237: Update README
- 0410286 WEB-1237: Update .gitignore
- abdbb10 WEB-1237: Create base extension structure
- 6de8769 WEB-1236: Add dev tools
- ea45331 WEB-1235: Add base composer.json
- 991574d Initial commit

## Contributors

- Cry0nicS
- Rico Sonntag

