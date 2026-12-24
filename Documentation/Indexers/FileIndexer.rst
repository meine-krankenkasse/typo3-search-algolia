..  include:: /Includes.rst.txt

..  _indexers-file:

============
File indexer
============

The file indexer indexes files from the file collections selected in the indexing service, and the files that content elements show if :guilabel:`Include files shown in content` is enabled there. For PDF files it also extracts the text content.

..  _indexers-file-shown:

Files shown in content
======================

With :guilabel:`Include files shown in content` enabled, a file with an allowed extension is indexed as long as at least one public content element on the selected pages embeds or links it and the file is not :ref:`excluded <indexers-file-exclude>`. An element that is hidden, outside of its start and end time or restricted does not count, and neither does an element on such a page or below a page that extends such a state to its subpages. Content on a page with :guilabel:`Include in Search` disabled does not count either. Restricted elements count when the :ref:`exclusion of restricted content <configuration-restricted-content>` is switched off. The type of the content element does not matter. Files of the selected file collections are indexed in addition, whether or not content shows them, with the exceptions named below. Without a selected collection only the shown files are indexed.

The queue worker compares the shown files with those of its previous run. It queues a file that content has started to show since then, and removes the document of a file that no content shows any longer, unless a selected file collection holds the file or another file indexing service that writes to the same index accepts it. A newly shown file is indexed in the same run if the number of records that a run may index allows it, otherwise it waits in the queue for a later run, see :ref:`indexers-queue`. The first run queues all shown files. An indexing service that uses neither this option nor a selected file collection is left out of this comparison and keeps its documents. This does not hold when a service that takes part in the comparison writes to the same index. The document of a file that starts or stops being shown is then removed, unless one of the participating services of that index accepts the file.

Keep the following in mind:

*   Links are taken from the reference index of TYPO3. It is kept up to date when an editor saves a record. After an import that writes to the database directly, run ``vendor/bin/typo3 referenceindex:update``.
*   In a text, a link is found when TYPO3 stores it as a link to the file, as the link browser does. An address that is stored as a plain URL, for example one with the domain, is not found.
*   Files that only a page, a news record or the output of a plugin shows do not count, and neither do the files of a file collection that a content element shows.
*   Files in a record of another table that belongs to a content element, for example the slides of a slider with a table of their own, do not count.
*   An element inside a hidden container of another extension counts as visible. Hide the element itself to keep its files out of the index.
*   The files of a static file collection are not queued when the whole indexing service is queued, unless content shows them. If the collection is selected, such a file is queued when its metadata is saved or when it is queued from its context menu.
*   A selected file collection that is hidden or outside of its start and end time does not hold its files. They are queued when the whole indexing service is queued, but with this option enabled the next run of the worker takes them out of the queue again and removes their documents, unless content shows them.
*   A file that TYPO3 has marked as missing does not count, although content still shows it.
*   When it cannot be decided which content elements are public, for example because a listener fails, an error is logged and the worker does not update the shown files. The files in the queue wait for a run in which it can be decided. This applies to the files of every indexing service.
*   After the option was disabled, the next run of the worker removes the documents of the shown files, except those of the selected file collections. This covers the files that an earlier run of the worker has seen. If you disable the option before the worker ran, queue the indexing service again in the Queue module, which replaces its entries in the queue. Without a selected file collection this queues the files of every collection.

..  _indexers-file-exclude:

Excluding a file
================

The extension adds an :guilabel:`Include in Search` option to the file
metadata, on a new :guilabel:`Behaviour` tab. It is enabled by default.
Disable it to keep a file out of the index.

..  figure:: /Images/FileIndexer-001.png
    :alt: File metadata, Behaviour tab with the Include in Search toggle
    :class: with-border with-shadow
    :zoom: lightbox

    Exclude a file from indexing

..  _indexers-file-context-menu:

Context menu
============

A single file can be queued directly with the context menu entry
:guilabel:`Add to the Algolia search queue` in the :guilabel:`Media` module.

..  _indexers-file-fields:

Fields
======

In addition to the :ref:`standard fields <indexers-standard-fields>`, the
file indexer sends:

..  list-table::
    :header-rows: 1
    :widths: 20 80

    *   -   Field
        -   Description
    *   -   ``extension``
        -   The file extension.
    *   -   ``mimeType``
        -   The MIME type of the file.
    *   -   ``name``
        -   The file name.
    *   -   ``size``
        -   The file size in bytes.
    *   -   ``url``
        -   The public URL of the file, without the leading slash for
            files in a local storage.
    *   -   ``content``
        -   The extracted text, only for PDF files. See
            :ref:`indexers-file-content`.

..  _indexers-file-content:

PDF content
===========

Lines that repeat at the top or bottom of most pages, such as a document
title or a footer, are removed from the extracted text. This detection
needs a document with a few pages, shorter documents keep all their lines.

The text is then shortened to a maximum size, without cutting a multi-byte character in half. Text beyond that point is not searchable. A record that Algolia still rejects as too big is handled by the worker, see :ref:`indexers-queue`.

The maximum size and the number of pages from which repeating lines are removed can be set in the backend under the extension configuration of this extension, or in PHP, for example in :file:`config/system/additional.php`:

..  code-block:: php
    :caption: Settings for the PDF content

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['fileContentMaxBytes'] = 80000;
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['recurringLinesMinPages'] = 3;

..  confval:: fileContentMaxBytes
    :type: integer
    :default: 8000

    The size of the extracted text in bytes. The default stays below the record size limit of the free Algolia plan. A paid plan allows larger records and also limits the average size of all records, see the `service limits of Algolia <https://www.algolia.com/doc/guides/scaling/algolia-service-limits>`__. Leave room for the other fields of the record.

..  confval:: recurringLinesMinPages
    :type: integer
    :default: 3

    The number of pages from which repeating lines are removed. The smallest accepted value is 2.

A value that is not a whole number in the accepted range is ignored, and the default applies.

TYPO3 can write these settings together with all other values of the extension into :file:`config/system/settings.php`, see :ref:`the note on the credentials <configuration-credentials>`.

The mapped metadata fields and the allowed file extensions default to:

..  code-block:: typoscript
    :caption: Default configuration of the file indexer

    module.tx_typo3searchalgolia.indexer.sys_file_metadata {
        fields {
            title = title
            description = description
            alternative = alternative
            creator = author
        }

        # Comma-separated list of allowed file extensions
        extensions = pdf
    }

Indexed file content becomes searchable. The protection of non-public storages is not evaluated. Their files are indexed like public ones. Keep sensitive documents out of the indexed file collections and, with :guilabel:`Include files shown in content` enabled, out of public content, or exclude them individually.
