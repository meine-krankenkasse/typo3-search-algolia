# 1.9.0

## FEATURE

- WEB-1697: The content of a page record includes the inline child content elements of the elements taken for the page, also from columns excluded with `excludeColPos`. A child from an excluded column is added only if anonymous visitors may see it, its parent and the visible inline parents above that one by their user group. Where there are several inline parents, one open chain is enough, and a parent that is hidden, deleted or outside its publication window ends a chain. `PageContentElementResolverInterface` returns these elements.
- WEB-1697: The constructor of `UpdateAssembledPageDocumentEventListener` takes a `PageContentElementResolverInterface` in place of the `ContentRepositoryInterface`. A subclass has to pass it on.
- WEB-1697: `BeforeInlineChildrenFollowedEvent` lets a site package stop the inline relations of an element from being followed. Children in columns that are not excluded or held by another followed element are not affected.

## FIX

- WEB-1697: Leave unpublished workspace drafts out of the content of page records.

Queue the pages again after the update, so that the records in the index are built anew.

## Contributors

- Rico Sonntag

# 1.8.1

## FIX

- GH-38: A file that an editor uploads in the file list is queued right after the upload. The flag that keeps a file out of the search is read from the record of the file when the file object does not carry it yet.

## Contributors

- Rico Sonntag

# 1.8.0

## FEATURE

- WEB-1587: Remove the documents and queue items of records that are deleted, hidden, moved or replaced, and only for commands that DataHandler really carried out. A deleted page takes its subpages, content elements, translations, inline children, records of other indexed tables and nested site roots along, each with the indexing services of its own site. A save and a move decide the affected subtree again with the services of the site it belongs to, and a document is removed only when no consulted service of its index accepts the record. The publish of a workspace delete or move is handled like the command itself, and a deleted file takes its document and queue entry with it. Documents are removed in blocks and the removal stops after repeated failures of the search engine. See "When records are indexed" in the manual.
- WEB-1587: Leave the files of a recycler folder out of the index.

## FIX

- WEB-1587: The route that queues one file checks the same permissions as the context menu entry. It answers the same for a file that is not indexed and for one the user may not edit, and it no longer registers a file record for an unknown file.
- WEB-1587: Leave the content of a hidden page, and of a page outside its publication window, out of the queue.

## MISC

- WEB-1587: Interface changes. `IndexerInterface::enqueueMultiple()` is removed, use `enqueueEligible()`, which returns the accepted UIDs. `SearchEngineInterface::documentDelete()` and `deleteFromIndex()` are removed, use `deleteManyFromIndex()`. The single record methods of `RecordHandlerInterface` are replaced by methods for several records. `DataHandlerRecordDeleteEvent` is dispatched before DataHandler checks the permissions, the documents are removed on the new `DataHandlerRecordDeletedEvent`, and `DataHandlerRecordDeleteRefusedEvent` discards what was collected.
- WEB-1587: Keys on the parent fields of the inline relations of `tt_content` make the lookup of the inline children of a record fast. They belong to the site package of a project and are not required for correctness.

## Contributors

- Rico Sonntag

# 1.7.1

## MISC

- WEB-1567: Replace the Markdown documentation with sources in the TYPO3 documentation format, so the manual is rendered on docs.typo3.org and linked from the TER listing. The README links the manual and lists the extension versions per TYPO3 version.

## Contributors

- Rico Sonntag

# 1.7.0

## FEATURE

- WEB-1461: Requeue the records of a system category after it changes. Saving, creating or deleting a `sys_category` in the live workspace puts the records assigned to it or to one of its visible subcategories through `sys_category_record_mm` into the indexing queue again, including records whose assignment the save itself removes. Pages below a hidden subpage of a recursively selected page tree are left out, like in a full rebuild of the queue. The new `CollectCategoryRecordsEvent` lets integrators add records that reference the category in another way. See "Category changes" in `Documentation/Indexers.md`.

## FIX

- WEB-1461: `FileIndexer::enqueueMultiple()` ignored the given UIDs and queued every file of the indexing service's collections. It now queues only the given files that pass the same checks as `enqueueOne()`.

## Contributors

- Rico Sonntag

# 1.6.0

## FEATURE

- WEB-1583: Add a TypoScript option `module.tx_typo3searchalgolia.indexer.pages.excludeColPos` to leave content elements on specific `colPos` values out of the page indexer's content aggregation (`include_content_elements`). Without it, `findAllByPid()` indexed every visible content element found under a page's `pid` regardless of `colPos`, so content parked in an unused column (e.g. a project's "Hidden" storage column) was indexed even though it never appears on the page. The standalone content element indexer is not affected. Backward compatible, the option is not set by default and then every `colPos` is indexed as before.

## Contributors

- Rico Sonntag

# 1.5.0

## FIX

- WEB-1582: Remove queue items whose record still exceeds the search engine's size limit after content truncation, instead of leaving them stuck in the queue and retrying them forever.

## FEATURE

- WEB-1582: Truncate extracted file content to stay within the search engine's per-record size limit, and strip repeated page headers/footers from PDF content before indexing. The truncation limit is configurable via the `$maxContentBytes` constructor argument.

## Contributors

- Rico Sonntag

# 1.4.0

## FEATURE

- WEB-1466: Add an optional `$fieldName` parameter to `CategoryLookupInterface::findAssignedToRecord()`, so callers can filter `sys_category_record_mm` by a fieldname other than `categories` (e.g. `topics`). Backward compatible, the existing caller keeps using the default.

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

