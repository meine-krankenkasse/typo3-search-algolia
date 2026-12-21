..  include:: /Includes.rst.txt

..  _indexers-file:

============
File indexer
============

The file indexer indexes files from the file collections selected in the
indexing service. For PDF files it also extracts the text content.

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

Indexed file content becomes searchable. The protection of non-public
storages is not evaluated. Their files are indexed like public ones. Keep
sensitive documents out of the indexed file collections, or exclude them
individually.
