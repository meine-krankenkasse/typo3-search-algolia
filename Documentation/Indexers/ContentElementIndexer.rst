..  include:: /Includes.rst.txt

..  _indexers-content-element:

=======================
Content element indexer
=======================

The content element indexer creates one Algolia record per content
element. This gives more precise results than page records and keeps
records small on pages with a lot of content.

Which content element types are indexed is set with
:confval:`indexing-service-content-element-types`.

..  _indexers-content-element-fields:

Fields
======

In addition to the :ref:`standard fields <indexers-standard-fields>`, the
content element indexer sends:

..  list-table::
    :header-rows: 1
    :widths: 20 80

    *   -   Field
        -   Description
    *   -   ``site``
        -   The domain of the page's site.
    *   -   ``url``
        -   The URL of the page with an anchor to the content element
            (``#c<uid>``), if the page belongs to a site.

The mapped content element fields default to:

..  code-block:: typoscript
    :caption: Default field mapping of the content element indexer

    module.tx_typo3searchalgolia.indexer.tt_content.fields {
        header = title
        subheader = subTitle
        bodytext = description
    }

The same mapping is used for the ``content`` field of the
:ref:`page indexer <indexers-page-fields>` when content elements are
included in page records.

..  _indexers-content-element-event:

Keeping an element out of the index
===================================

A site can keep content elements out of the index by a rule of its own, for example by a field that hides an element in the frontend. Before a content element is taken into the index, the event ``MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent`` is dispatched for it. A listener reads the full row of the element with ``getElement()`` and calls ``exclude()`` to keep it out. The element then gets no document of its own, an existing document is removed, and its text is left out of the ``content`` field of the page document.

..  code-block:: php
    :caption: EXT:my_site_package/Classes/EventListener/KeepMembersOnlyContentOut.php

    namespace Vendor\MySitePackage\EventListener;

    use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeContentElementIndexedEvent;
    use TYPO3\CMS\Core\Attribute\AsEventListener;

    #[AsEventListener('my-site-package/keep-members-only-content-out')]
    final class KeepMembersOnlyContentOut
    {
        public function __invoke(BeforeContentElementIndexedEvent $event): void
        {
            if ((int) ($event->getElement()['tx_mysitepackage_members_only'] ?? 0) === 1) {
                $event->exclude();
            }
        }
    }

These rules apply:

*   Every element is decided on its own. The elements inside an excluded container or accordion stay in the index unless the listener excludes them too.
*   The event is also dispatched while :ref:`restricted content <configuration-restricted-content>` is indexed. While it is kept out, a restricted element is left out without the event. An element that is deleted, hidden or outside its publication period is always left out without the event.
*   When a content element is saved, the other content elements of the same page are decided again, because the answer of the listener can depend on the saved element. This puts more entries into the queue. Without a listener this does not happen.
*   A change of anything else the listener reads, such as an element on another page or a record of another table, and the deletion or the move of a content element do not reliably decide the dependent elements again. Save an element of their page afterwards or rebuild the index.
*   Files that an excluded element uses are not covered, unless they are indexed as :ref:`files shown in content <indexers-file-shown>`, and a removal the search engine did not accept is not queued again, see :ref:`restricted content <configuration-restricted-content>`.
*   If a listener throws an exception or cannot be created, no element is indexed on an unknown answer, and the documents of the undecided elements stay as they are. The queue worker logs the error and keeps the entry. If a listener had already excluded the element, its document is removed all the same. A kept entry counts towards the limit of each run, so many of them can delay other entries. A page gets no ``content`` while the listener fails for an element whose text the page takes, and the error is logged. When an element is saved, the error is logged and the elements it concerns are not queued. Those already known to be excluded, restricted or not visible are removed from the index. Their page is still queued if its indexing service includes content elements. Save the element again once the listener works. When the access of a page changes, the restricted records of its tree and its content elements already known to be excluded or not visible are still removed from the index. Content elements that became public can be missing from the queue, and so can subpages. Queue every indexing service again once the listener works.

After a listener was added, changed or removed, rebuild the index. Stop the queue worker, queue every indexing service again in the Queue module, clear every index in the administration module and start the queue worker. If the Queue module shows an error for an indexing service, its entries for indexing are gone and nothing was queued. Do not clear the index in that case. Correct the listener and queue the service again first.
