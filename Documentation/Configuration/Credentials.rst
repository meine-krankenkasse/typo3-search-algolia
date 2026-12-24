..  include:: /Includes.rst.txt

..  _configuration-credentials:

===================
Algolia credentials
===================

Store the Algolia credentials in :file:`config/system/additional.php`,
under the extension key ``typo3_search_algolia``:

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia'] = array_merge(
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia'] ?? [],
        [
            'appId' => getenv('ALGOLIA_APP_ID'),
            'apiKey' => getenv('ALGOLIA_API_KEY'),
        ]
    );

..  confval:: appId
    :type: string

    Your Algolia application ID.

..  confval:: apiKey
    :type: string

    An Algolia API key restricted to the indexes of this installation, with
    the ACLs ``addObject``, ``deleteObject``, ``deleteIndex`` and
    ``listIndexes``. ``deleteIndex`` and ``listIndexes`` are needed for
    clearing and listing indexes in the administration module.

Both values are shown in the Algolia dashboard.

..  warning::
    Do not use the Admin API key, and do not use this key in the frontend.
    Keep it out of version control, for example by reading it from an
    environment variable as shown above.

The extension configuration of this extension has a form in the backend, see :ref:`indexers-file-content`. Because of it TYPO3 can write the values that apply, the credentials from :file:`additional.php` included, into :file:`config/system/settings.php`, for example during ``typo3 extension:setup``. Keep that file out of version control, or check it for the API key before you commit it. Saving the form in the backend keeps only the fields of the form in :file:`settings.php`, so set the credentials and ``excludeRestrictedContent`` in :file:`additional.php`.

If ``typo3/cms-lowlevel`` is installed, the backend module
:guilabel:`System > Configuration` shows the API key as ``******``. The
application ID stays visible.

..  _configuration-restricted-content:

Restricted content
==================

Records that visitors who are not logged in cannot see stay out of the
index. This covers pages and content elements restricted to frontend user
groups, news records with such a restriction, the pages below a restricted
page that extends its access to its subpages, pages in a backend user
section, and the translations of these records.

A content element inside a restricted container element, or held by a restricted page, content element or news record, is left out as well, even without a restriction of its own. A page below a restricted page with :guilabel:`Extend to Subpages` counts as restricted here too. The container is found by the field of the container extension, the other records by an inline relation to the content elements that has a ``foreign_field``. If the relation has a ``foreign_table_field`` too, that field of the content element has to name the table of the record. A content element that a restricted record holds in another way, for example by an MM relation, needs a restriction of its own. A restricted content element is also left out of the text of its page.

The option is on by default. It is switched off in the extension
configuration, for example in :file:`config/system/additional.php`:

..  code-block:: php
    :caption: Index restricted records as before

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = false;

Only ``false``, ``0`` and ``'0'`` switch it off.

To switch it on again, set ``true``. Removing the line is not enough where TYPO3 has copied the value into :file:`config/system/settings.php`, see :ref:`configuration-credentials`. The copy holds the value of the environment in which TYPO3 wrote it, so check the file where another environment reads it too.

When the access to a record or to a page tree changes, the documents of the records that became restricted are removed from every available index, and the records that became public are queued again. The content elements that a container, a content element or a news record holds in one of these ways are decided again when its access changes. If such an element lies on another page than the record that holds it, save that page as well, because the text of the element in the document of that page is not updated. An exception is a content element that lies outside the changed page tree and is held by a page of that tree or by a content element on such a page, directly or through further content elements. It is not decided again, so its document and its text in the document of the page it lies on stay as they are. Save each of these elements again or rebuild the index in this case. A lookup that fails is logged and leaves the content as it is until the record is saved again or the index is rebuilt. The queue worker checks every queue item once more before it indexes the record.

..  warning::
    Documents that are in an index already stay there until the record is
    saved again or the index is rebuilt. After the update, and also after
    the option is switched on, stop the queue worker, queue every indexing
    service again in the Queue module, clear every index in the
    administration module and start the queue worker. The same applies
    after access restrictions were set without the backend, for example by
    an import.

The option does not cover files, unless they are indexed as :ref:`files shown in content <indexers-file-shown>`. An indexing service that is hidden is not reached when documents are removed. A removal the search engine did not accept is logged. A removal because a record became restricted is not queued again, so the document stays until the record is saved again or the index is rebuilt. Where the record is still queued for indexing, the worker checks it again when it reaches the item and removes the document then. The retry of removals that follow a deletion, a move or a save is described in the indexer chapter.

