..  include:: /Includes.rst.txt

..  _indexers:

========
Indexers
========

An indexer knows how to read, process and index the records of one
record type. There is exactly one indexer per record type, and any number
of indexing services (see :ref:`configuration-indexing-service`) can
configure it.

..  toctree::
    :maxdepth: 1
    :titlesonly:

    PageIndexer
    ContentElementIndexer
    NewsIndexer
    FileIndexer

..  _indexers-standard-fields:

Standard fields
===============

Every indexer sends these fields to Algolia:

..  list-table::
    :header-rows: 1
    :widths: 20 80

    *   -   Field
        -   Description
    *   -   ``uid``
        -   The UID of the record.
    *   -   ``pid``
        -   The page ID of the record.
    *   -   ``type``
        -   The record type, i.e. the table name.
    *   -   ``indexed``
        -   The time of indexing.
    *   -   ``created``
        -   The creation time of the record, if available.
    *   -   ``changed``
        -   The time of the last change of the record, if available.

..  _indexers-field-mapping:

Field mapping
=============

Which record fields are sent to Algolia, and under which attribute name,
is configured per table in TypoScript under
``module.tx_typo3searchalgolia.indexer.<table>.fields``, in the form
``<record field> = <attribute name>``. The defaults are listed on the
page of each indexer.

..  warning::
    When the console command ``mkk:queue:index:worker``, which sends the
    records to Algolia, runs on the command line (cron or the scheduler
    command), it has no request. It reads the TypoScript of the first
    website in the page tree, together with the conditions that apply to
    that website. The TypoScript of any further website is not read, so
    settings that differ between websites are not applied when records of
    the other websites are indexed.

..  note::
    Anyone holding the search key of your frontend can retrieve every
    indexed attribute. Hide personal data such as ``authorEmail`` with the
    Algolia index setting ``unretrievableAttributes``.

..  warning::
    The indexed values are not safe HTML. A text can contain characters such as ``<`` and even complete tags, for example from a code snippet that an editor wrote as text. Escape every value when a template or a script prints it.

..  _indexers-queue:

When records are indexed
========================

Records are indexed through the indexing queue:

*   Creating or updating a record in the backend queues it for reindexing. A hidden record, or one with :guilabel:`Include in Search` disabled, is removed from the queue and from the index instead. Deleting a record removes it from the queue and from the index once the record is really deleted. A delete that is refused changes nothing. An enabled record that no indexing service accepts any longer, for example a page of a page type that is not indexed or a file that was moved out of the indexed folder, is removed from the index when it is moved or when a save changes a field that can decide the acceptance. Those are the columns that enable, hide, time or delete a record, its parent, its language and its translation parent, the search flag, the page type, the content element type and the categories of a file. A save that names no field, such as an undelete or the publish of a workspace change, counts too, while a plain edit of a text field sends no removal request for such a record. A :ref:`restricted record <configuration-restricted-content>` and a content element that a :ref:`listener excludes <indexers-content-element-event>` are removed whatever field the save changes. The document of a rejected file is also removed when the file is queued by hand from its context menu. That entry is offered for files that at least one file indexing service accepts and whose metadata the user may edit. Queueing such a file removes its document from every index in which no consulted file indexing service accepts the file.

    The removal is decided for each search index separately. The consulted
    services are the indexing services of the record's own site and, for
    files, every file indexing service. The document is only removed from an
    index when none of the consulted services that write to that index
    accepts the record. A service of another site is not consulted, so the
    document is kept when such a service writes to the same index, and a
    warning is logged. The former site of a moved record is the exception,
    see below.

    A file is only treated as no longer accepted when the allowed file extensions are configured. Otherwise its document is kept and a warning is logged. A file whose extension is no longer in the allowed list is rejected like any other file, so renaming or replacing a file with one of another extension removes its document. A file indexing service without a file collection, or with hidden ones only, rejects every file that it does not index as a :ref:`file shown in content <indexers-file-shown>`. If it is the only service that writes to its index and the extensions are configured, saving the metadata of such a rejected file with an allowed extension removes its document when the save changes a field that counts. A failure while removing the document of a rejected record is logged as an error and does not abort the save. An enabled record that the backend creates and a file that is uploaded or copied under a new name normally have no document yet, so nothing is removed for them. A file that is replaced, through an upload with the conflict mode replace or with the replace function of the file list, keeps its metadata record and goes through the check.

    Deleting a page also removes its subpages, the content elements on all
    of them, the translations of the pages and the records of other indexed
    tables that are stored on them, for example news, from the index. This
    includes hidden content elements and ones outside of their start and
    end time, and the subtree below recycler and backend user section
    pages. The indexing services are resolved before the deletion, so the
    documents are removed as well when the indexing service records are
    stored in the deleted tree. The documents are removed with the
    indexing services of the site of the deleted page and of every site
    root below it. A record that DataHandler leaves behind below the
    deleted page, for example a content element the user may not edit,
    keeps its document.

    Publishing a delete or a move from a workspace is handled like the live
    command. The publish deletes or moves the live record through the
    version command, so the documents are removed or decided for the
    parent that the live record has after the publish. This needs the
    workspaces extension, see :ref:`installation-workspaces`.

    Deleting the translation of a page removes the records of that language that are stored on the page of the default language. Deleting a record also removes its translations and the child records of its inline relations that store the children through a foreign field, for example the items of a content element. If the relation has a foreign table field too, that field of the child has to name the table of the record. The translations of these child records are removed too, as far as they are deleted with the record. A relation whose configuration keeps its children when the parent is deleted is not followed by DataHandler, so the documents of such children stay. Children that the parent stores as a list in a field of its own are not looked at.

    Deleting a file in the file list removes the document of the file. An
    error that the search engine raises is logged and does not abort the
    deletion. The documents are removed in blocks, and a block that fails
    does not stop the next one.

    A search engine that fails on consecutive blocks ends that removal, and what was not sent is logged. An unreachable search engine therefore costs the request of the editor a few failed removal calls for each table and indexing service of the deletion, and not one for every block. A record whose document was not removed is queued as a removal for that indexing service, also when the record still exists, for example after a move to another site. The queue worker does not index such an item. It repeats the open removals at the start of every run, those of one indexing service together, until the search engine takes them. The item shows in the Queue module while the removal is open, and queueing the indexing service again keeps it. Deleting the entries of a table there drops its open removals too. When the record is accepted by that indexing service again, it is indexed and its open removal is gone. The removal of a record that became restricted is not queued again, see :ref:`the chapter on restricted content <configuration-restricted-content>`.

    A removal cannot reach an indexing service that is hidden or deleted. The document can then stay in the index of that service, whether its queue item stays or the worker drops it with a warning. To remove such documents, show a hidden service again and rebuild the index as described in :ref:`the chapter on restricted content <configuration-restricted-content>`. For a deleted service, rebuild the index the same way. Clearing it removes these documents too, as long as a search engine record that is not hidden still names that index. Otherwise clear the index in the Algolia dashboard. A removal for an indexing service whose search engine record is gone is not queued, and its document stays in the index until the index is cleared and built again. If several indexing services of a table write to the same index, an open removal of one of them can remove a document that another one has written since. Save the record again in this case.

    A record with a start time in the future or an end time in the past, for example a page or content element, is not accepted by the indexer, so its document is removed when it is saved. The queue worker handles a record whose start time was reached since its previous run like a saved one, so it is queued without an editor doing anything. The first run of the worker only remembers its time. If a record started before that first run, save it again or queue the records anew. Do the same for a record that the log names because the access to it was unknown when it started. If such a record is a page with :guilabel:`Extend to Subpages` enabled, queue the records anew, because saving the page does not always queue its subpages.

    A save that leaves a page enabled removes the document of the saved
    record itself, in the cases named above, and not the ones of the subpages
    and content elements that it queues along with it. A save that hides a page removes the
    content elements of that page. Its subpages are decided only when the
    page has :guilabel:`Extend to Subpages` enabled after the save, in which
    case their documents are removed, or when the same save switches it off,
    in which case they are queued again. The move
    of a page decides its subpages and their content elements, see below.
    The translations and workspace versions of file metadata are not
    decided, because their own save leaves the document of the live
    record.

    A record that is moved to another site, a page, a content element or a
    record of another indexed table, is also checked against the indexing
    services of its former site, so its document is removed from the index of
    that site, unless a service of either site that writes to the same index
    still accepts the record.

    The subpages of a moved page and their content elements are decided the same way, also when the page stays in its site and only leaves the selected page tree of a service. The records that are still accepted are queued again. A site root below the moved page keeps its own site and is left out together with everything below it, and a site root that is moved does not change the site of its tree, unless a hidden page that extends its state hides the new location, which removes the tree. A page that is hidden or not published at the moment and extends that state to its subpages is decided itself, but what lies below it is not, and neither are the subpages of a moved page that is in that state. The page that a content element was moved away from is queued again by the page indexing services of its own site that include content elements, and so is the page that received the element. The translations of a page are not decided. The page walk of an indexing service covers the default language only, and a page indexing service without a page selection accepts translations as well, which a move does not decide. The translations of a moved record that is not a page are decided with it. So are its inline child records of every indexed table and their translations, except for child records that are pages or file metadata. This holds for the relations that store the children through a foreign field. If the relation has a foreign table field too, that field of the child has to name the table of the record.

    The records of other indexed tables that are stored on a moved page
    are not decided again.

    The indexing services are resolved after the move. Whether a service
    that is stored inside the moved tree is taken for one of the former or
    one of the new site depends on cached rootlines, so the move of such a
    tree can leave documents of the former site in place. The configuration
    of the indexing service says how to avoid this, see
    :ref:`configuration-indexing-service`.

    The saved record itself is only queued by indexing services of its own
    site, see :ref:`configuration-search-engine`, except for files, which
    every file indexing service considers. Saving an enabled page also
    queues its content elements for every content element indexing service
    that covers them, whatever site the service belongs to. Saving a hidden
    page, one with :guilabel:`Include in Search` disabled or one that is
    outside of its publication window removes its content elements from the
    queue and the index instead. A content element on such a page is not
    queued either, because the page itself is not indexed. A visible page
    below a hidden page, or one outside of its publication window, is not
    affected, unless that page has :guilabel:`Extend to Subpages` enabled.
    The frontend hides its subpages as well, so their documents and the
    ones of their content elements are removed with it, and queued again
    when the page is shown again. While such a page is hidden, saving or
    moving a page or content element below it does not queue the record,
    its document is removed instead. Pages below a hidden subpage that does
    not extend its state are skipped like in the :guilabel:`Queue` module
    and are not queued again.
*   Saving or deleting a category queues the records assigned to it, and
    those assigned to its subcategories, again, because an indexed document
    can carry values derived from its categories. A record whose assignment
    the save removed is queued as well. The records stay in the index and
    searchable until the worker has indexed them again. Changes made in a
    workspace are not considered. An extension can add records that reference
    a category in another way, for example through a plain column, by
    listening to the event
    ``MeineKrankenkasse\Typo3SearchAlgolia\Event\CollectCategoryRecordsEvent``.
*   The :guilabel:`Queue` backend module queues all records of the selected indexing services. It skips hidden subpages of the pages selected in :guilabel:`Pages (recursively)`, together with their subpages and the records on them. It also skips everything below a subpage that is outside of its publication window and has :guilabel:`Extend to Subpages` enabled.
*   The console command ``mkk:queue:index:worker``, usually run as a scheduler task, queues the records whose start time was reached since its previous run, updates the :ref:`files shown in content <indexers-file-shown>`, processes the queue and sends the records to Algolia. A record that Algolia rejects as too big is logged as a warning and removed from the queue without being indexed, so that it does not fail again on every run.
