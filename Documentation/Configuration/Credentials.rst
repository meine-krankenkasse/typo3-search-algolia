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
section, and the translations of these records. A content element inside
a restricted container element, or attached to a restricted news record, is
left out as well, even without a restriction of its own. The container is
found by the field of the container extension, a news record by its inline
relation to the content elements. A restricted content element is also left
out of the text of its page.

The option is on by default. It is switched off in the extension
configuration, for example in :file:`config/system/additional.php`:

..  code-block:: php
    :caption: Index restricted records as before

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['typo3_search_algolia']['excludeRestrictedContent'] = false;

Only ``false``, ``0`` and ``'0'`` switch it off.

When the access to a record or to a page tree changes, the documents of
the records that became restricted are removed from every index, and the
records that became public are queued again. The content elements inside a
container or a news record are decided again when its access changes. A
lookup that fails is logged and leaves the content as it is until the record
is saved again or the index is rebuilt. The queue worker checks every queue
item once more before it indexes the record.

..  warning::
    Documents that are in an index already stay there until the record is
    saved again or the index is rebuilt. After the update, and also after
    the option is switched on, stop the queue worker, queue every indexing
    service again in the Queue module, clear every index in the
    administration module and start the queue worker. The same applies
    after access restrictions were set without the backend, for example by
    an import.

The option does not cover files. An indexing service that is hidden is not reached when documents are removed. A removal the search engine did not accept is logged. A record that is deleted, hidden or expired is then queued again, and the queue worker repeats the removal until the search engine takes it. For a record that can still be read no retry is scheduled, so its document stays until the record is saved again or the index is rebuilt. The worker checks a record that still has a queue item again when it reaches the item and removes its document then.

