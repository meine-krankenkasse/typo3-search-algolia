..  include:: /Includes.rst.txt

..  _configuration-exclude-colpos:

=================================
Excluding content element columns
=================================

With :confval:`indexing-service-include-content-elements` enabled, the page
indexer adds the text of every visible content element found on a page to
the page's ``content`` attribute. This includes content stored in columns
that the page templates of the site never render, for example a
project-specific storage column for unused elements.

To leave such columns out, list their ``colPos`` values in the TypoScript
option ``excludeColPos``:

..  code-block:: typoscript
    :caption: EXT:my_site_package/Configuration/TypoScript/setup.typoscript

    module.tx_typo3searchalgolia.indexer.pages.excludeColPos = 9999

The example value is specific to a site. Only list columns that your page
templates do not render. Column ``0`` is the default main content column of
TYPO3, so listing it on a site that renders it removes the main content
from the index.

..  confval:: excludeColPos
    :name: typoscript-exclude-colpos
    :type: comma-separated list of integers
    :default: not set

    The ``colPos`` values whose content elements are left out of the
    ``content`` attribute of page records, except for
    :ref:`inline children <configuration-exclude-colpos-inline-children>`.
    Whitespace around the entries is
    ignored. An entry that is not a plain whole number is ignored as well,
    for example letters, decimals, numbers with leading zeros or a plus
    sign. A typo can therefore never be read as ``colPos`` 0. Because such
    an entry is dropped silently, check the result after changing the
    option.

..  _configuration-exclude-colpos-behavior:

How the option behaves
======================

*   Any ``colPos`` can be listed, including columns that are not part of a
    backend layout, such as the child columns of container elements.
*   Only the listed columns are excluded. A column that is not listed, for
    example a storage column added later or the child columns of a disabled
    container element, stays indexed.
*   Workspace drafts are never part of the ``content`` attribute, whatever
    their column and whether or not the option is set.
*   If the option is not set, nothing is excluded and every ``colPos`` is
    indexed. Do not assign an empty value in your own TypoScript, leave the
    option out instead.
*   The option applies to all indexing services of type
    :guilabel:`Pages` that have :guilabel:`Include content elements`
    enabled.
*   The :ref:`content element indexer <indexers-content-element>` is not
    affected. It keeps indexing all content elements regardless of
    ``colPos``. If you also run an indexing service of that type, content in
    the excluded columns stays searchable through it.

..  _configuration-exclude-colpos-inline-children:

Inline child elements
=====================

Some content element types hold their entries as content elements of their
own, connected by an inline (IRRE) field, for example the entries of an
accordion. Such children are often stored in a column that the page templates
do not render on its own. Within the rules below, an inline child of a content
element that is taken for the page is therefore indexed whatever its column.

*   A visible element is one of the live version of the page that is not
    hidden, not deleted and inside its publication window.
*   The parent is taken if it is visible and either stands in a column that is
    not listed or is such an inline child itself.
*   The child in a listed column has to be visible and on the same page, and
    the inline field of the parent type has to hold the UID of the parent.
*   A child in a listed column, its parent and the visible inline parents above
    that one have to be open to anonymous visitors, which means that they are
    not restricted to a frontend user group. "Hide at login" counts as open.
    Where an element has several inline parents, one chain of open parents up
    to an element without a visible inline parent is enough. A ring of inline
    relations has no such element. The access setting of an element in a column that is not
    listed does not decide whether its own text is indexed.
*   The children of a parent that is restricted, hidden, deleted or outside its
    publication window are left out if they stand in a listed column, unless
    another followed element holds them.
*   :confval:`indexing-service-content-element-types` applies to the type of
    each element on its own, so the type of a child has to be selected.
*   The inline fields are read from the TCA of the parent type. They need
    ``foreign_table`` set to ``tt_content`` and a ``foreign_field``. Fields with
    ``foreign_table_field`` or ``foreign_match_fields`` and MM relations are not
    followed.

..  _configuration-exclude-colpos-inline-children-event:

Not following an element
------------------------

A site can hide a content element by means the rules above do not know, for
example through a field of its own. Before the inline relations of an element
are followed, the event
``MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent``
is dispatched. A listener reads the element with ``getElement()``, all visible
live elements of the page with ``getPageElements()`` and the excluded columns
with ``getExcludedColPos()``, and calls ``skipChildren()`` so that the inline
relations of this element are not followed. This does not affect the text of the
element itself, children in a column that is not listed or children that another
followed element holds. The event is not dispatched while ``excludeColPos`` is
not set.

..  code-block:: php
    :caption: EXT:my_site_package/Classes/EventListener/KeepInlineChildrenOut.php

    namespace Vendor\MySitePackage\EventListener;

    use MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent;

    final class KeepInlineChildrenOut
    {
        public function __invoke(BeforeInlineChildrenFollowedEvent $event): void
        {
            if ((int) ($event->getElement()['tx_mysitepackage_members_only'] ?? 0) === 1) {
                $event->skipChildren();
            }
        }
    }

..  code-block:: yaml
    :caption: EXT:my_site_package/Configuration/Services.yaml

    services:
        Vendor\MySitePackage\EventListener\KeepInlineChildrenOut:
            tags:
                -   name: event.listener
                    identifier: 'my-site-package/keep-inline-children-out'
                    event: MeineKrankenkasse\Typo3SearchAlgolia\Event\BeforeInlineChildrenFollowedEvent

..  _configuration-exclude-colpos-inline-children-limits:

Limits
------

*   The extension does not know the containers of other extensions. For an
    element inside a hidden or restricted container that is itself taken and
    open, the inline children are added, those reached through a child in a
    listed column included, unless a listener of
    ``BeforeInlineChildrenFollowedEvent`` skips them.
*   A translated parent is judged by its own visibility only, not by that of
    the record it translates.
*   A hidden or deleted inline parent, or one outside its publication window,
    ends the chain. Neither its user group nor one of an element above it is
    looked at.

..  _configuration-exclude-colpos-where:

Where to set the option
=======================

Set the option in the TypoScript of your site package, so it is versioned
and identical on every environment. A value entered in the :guilabel:`Setup`
field of a TypoScript template record in the backend is stored in the
database. It is not deployed with the code and has to be maintained on each
environment separately. By default only administrators can edit template
records.

When the indexing runs on the command line, as the queue worker does, the
TypoScript is resolved for the first site root page and not for the site of
the page being indexed. On a multi-site installation, set the option in
TypoScript that applies to all sites, such as a site package that the root
template of every site includes.

..  _configuration-exclude-colpos-reindex:

Reindexing after a change
=========================

Content that was indexed before the option changed stays in the index until
the pages are indexed again. Queue the pages again after changing the
option, see :ref:`indexers-queue`.
