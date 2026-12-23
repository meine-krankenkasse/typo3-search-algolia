..  include:: /Includes.rst.txt

..  _indexers-page:

============
Page indexer
============

The page indexer indexes TYPO3 pages, optionally together with their
content elements (see :confval:`indexing-service-include-content-elements`).

..  _indexers-page-exclude:

Excluding a page
================

Disable :guilabel:`Include in Search` in the page properties to keep a
page out of the index. The option is on the :guilabel:`Behavior` tab.

..  _indexers-page-exclude-colpos:

Excluding content columns
=========================

The TypoScript option ``excludeColPos`` leaves the content elements of the given columns out of the page's ``content`` field, except for :ref:`inline children <indexers-page-inline-children>`. It only has an effect if
:confval:`indexing-service-include-content-elements` is set.

The value is a comma-separated list of ``colPos`` values in plain integer
notation. Entries in any other notation, such as letters, decimals, leading
zeros or a plus sign, are ignored, so a typo is never read as column ``0``. If
the option is empty or not set, content elements of every column are indexed.

..  code-block:: typoscript
    :caption: Leave the content elements of column 9999 out of the page content

    module.tx_typo3searchalgolia.indexer.pages.excludeColPos = 9999

The extension does not assign a value itself, so a value set by a site package
stays in effect.

..  _indexers-page-inline-children:

Inline child elements
=====================

Some content element types hold their entries as content elements of their own, connected by an inline (IRRE) field, for example the entries of an accordion. Such children are often stored in a column that the page templates do not render on its own. An inline child of a content element that is taken for the page can therefore be indexed from any column, under these rules:

*   A visible element belongs to the live version of the page, is neither hidden nor deleted and is inside its publication window.
*   The parent is taken if it is visible and either stands in a column that is not listed or is such an inline child itself.
*   The child in a listed column has to be visible and on the same page, and the column named by ``foreign_field`` of the inline field of the parent type has to hold the UID of the parent.
*   While :ref:`restricted content <configuration-restricted-content>` is kept out of the index, a child is left out if it or any inline parent above it is restricted.
*   :confval:`indexing-service-content-element-types` applies to the type of each element on its own, so where types are selected, that of a child has to be among them.
*   The inline fields are read from the TCA of the parent type. They need ``foreign_table`` set to ``tt_content`` and a ``foreign_field``. Fields with ``foreign_table_field`` or ``foreign_match_fields`` are not followed, and neither are MM relations without a ``foreign_field``.

..  _indexers-page-inline-children-event:

Not following an element
------------------------

A site can hide a content element by means the rules above do not know, for example through a field of its own. Before the inline relations of an element are followed, the event ``MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent`` is dispatched. A listener reads the element with ``getElement()``, all visible live elements of the page with ``getPageElements()`` and the excluded columns with ``getExcludedColPos()``, and calls ``skipChildren()`` so that the inline relations of this element are not followed. This does not affect the text of the element itself, children in a column that is not listed or children that another followed element holds. The event is not dispatched while ``excludeColPos`` is not set.

..  code-block:: php
    :caption: EXT:my_site_package/Classes/EventListener/KeepInlineChildrenOut.php

    namespace Vendor\MySitePackage\EventListener;

    use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent;
    use TYPO3\CMS\Core\Attribute\AsEventListener;

    #[AsEventListener('my-site-package/keep-inline-children-out')]
    final class KeepInlineChildrenOut
    {
        public function __invoke(BeforeInlineChildrenFollowedEvent $event): void
        {
            if ((int) ($event->getElement()['tx_mysitepackage_members_only'] ?? 0) === 1) {
                $event->skipChildren();
            }
        }
    }

..  _indexers-page-inline-children-limits:

Limits
------

*   A translated element is judged by its own visibility, not by that of the record it translates. While restricted content is kept out of the index, the user groups of that record do count.
*   An element inside a hidden container of another extension counts as visible. A listener of ``BeforeInlineChildrenFollowedEvent`` can keep its inline children out, and a listener of ``BeforeContentElementIndexedEvent`` can keep the element itself out, see :ref:`indexers-content-element-event`.
*   If records of another table hold content elements through the same column as a content element type and the relation of that type has no ``foreign_table_field``, a child of such a record can be taken for the content element with the same UID.

..  _indexers-page-fields:

Fields
======

In addition to the :ref:`standard fields <indexers-standard-fields>`, the
page indexer sends:

..  list-table::
    :header-rows: 1
    :widths: 20 80

    *   -   Field
        -   Description
    *   -   ``site``
        -   The domain of the page's site.
    *   -   ``url``
        -   The URL of the page, if the page belongs to a site.
    *   -   ``content``
        -   The text of the page's content elements, only if
            :confval:`indexing-service-include-content-elements` is set.

For pages, ``changed`` is the page's ``SYS_LASTCHANGED`` value. It holds
the latest change of the page or of its content as of the last frontend
rendering of the page. If the page has not been rendered yet, its own
last change time (``tstamp``) is used.

The mapped page fields default to:

..  code-block:: typoscript
    :caption: Default field mapping of the page indexer

    module.tx_typo3searchalgolia.indexer.pages.fields {
        title = title
        subtitle = subTitle
        nav_title = navTitle
        description = description
        abstract = teaser
        author = author
        keywords = keywords
    }
