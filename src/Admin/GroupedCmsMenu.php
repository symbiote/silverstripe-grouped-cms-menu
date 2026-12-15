<?php

namespace Symbiote\GroupedCmsMenu\Admin;

use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\GroupedList;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBText;
use SilverStripe\View\Requirements;

/**
 * Decorates {@link LeftAndMain} to provide a grouped/nested CMS menu.
 *
 * @package grouped-cms-menu
 */
class GroupedCmsMenu extends Extension
{

    private static array $menu_groups = [];

    /**
     * When you have larger menus, and/or multiple modules combining to the same menu,
     * this may require something more consistent.
     */
    private static bool $menu_groups_alphabetical_sorting = false;

    /**
     * @return ArrayList
     */
    public function GroupedMainMenu()
    {
        $items = $this->getOwner()->MainMenu();
        $result = ArrayList::create();
        $config = $this->getOwner()->config();
        $groupSettings = $config->get('menu_groups');
        $itemsToGroup = [];
        $groupSort = 0;
        $itemSort = 0;

        foreach ($groupSettings as $groupName => $menuItems) {
            // A group without a children list (config in another shape) is skipped, not a fatal error
            $groupChildren = $menuItems['children'] ?? [];
            if (!count($groupChildren)) {
                continue;
            }

            foreach ($groupChildren as $menuItem) {
                $itemsToGroup[$menuItem] = [
                    'Group'     => $groupName,
                    'Priority'  => (array_key_exists('priority', $groupSettings[$groupName])) ? $groupSettings[$groupName]['priority'] : $groupSort,
                    'SortOrder' => $itemSort
                ];
                $itemSort++;
            }

            $groupSort--;
        }

        foreach ($items as $item) {
            $code = $item->Code;

            if (array_key_exists($code, $itemsToGroup)) {
                $item->Group = $itemsToGroup[$code]['Group'];
                $item->Priority = $itemsToGroup[$code]['Priority'];
                $item->SortOrder = $itemsToGroup[$code]['SortOrder'];
            } else {
                $item->Group = $code;
                $item->Priority = is_numeric($item->MenuItem->priority) ? $item->MenuItem->priority : -1;
                $item->SortOrder = 0;
            }
        }

        $groupedList = GroupedList::create($items->sort(['Priority' => 'DESC']))->groupBy('Group');
        $menuIconStyling = '';
        foreach ($groupedList as $group => $children) {
            if (count($children)) {
                $active = false;

                foreach ($children as $child) {
                    if ($child->LinkingMode == 'current') {
                        $active = true;
                    }
                }

                $code = str_replace(' ', '_', $group);
                $class = str_replace('-', '\\', $code);
                $iconClass = null;
                $menuIcon = LeftAndMain::menu_icon_for_class($class);

                if (!empty($menuIcon)) {
                    $menuIconStyling .= $menuIcon;
                } else {
                    $iconClass = $this->getIcon($group, $code);
                }

                $result->push(ArrayData::create([
                    'Title'       => $this->getTitle($group, $code),
                    'IconClass'   => $iconClass,
                    'HasCSSIcon'  => strtolower($code),
                    'Code'        => DBField::create_field(DBText::class, $code),
                    'Link'        => $children->first()->Link,
                    'LinkingMode' => $active ? 'current' : 'link',
                    'Children'    => $this->filterChildren($children),
                ]));
            } else {
                $result->push($children->first());
            }
        }

        if ($menuIconStyling) {
            Requirements::customCSS($menuIconStyling);
        }

        return $result;
    }

    /**
     * Return the {@link LeftAndMain} subclass' `$menu_title` for each Level 1
     * menu item, or use the partial name of each child item from `$menu_groups`
     * config.
     *
     * @param string $group
     * @param string $code
     * @return string
     */
    public function getTitle($group, $code)
    {
        $class = str_replace('-', '\\', $code);

        if (class_exists($class)) {
            return LeftAndMain::menu_title($class);
        }

        return _t('GroupedCmsMenuLabel.' . $code, $group);
    }

    /**
     * Return the {@link LeftAndMain} subclass' `$menu_icon_class` or use the
     * name of the heading as per the `$menu_groups` setting in config.
     *
     * @param string $group
     * @param string $code
     * @return string
     */
    public function getIcon($group, $code)
    {
        $class = str_replace('-', '\\', $code);
        $groupSettings = $this->getOwner()->config()->get('menu_groups');

        if (class_exists($class)) {
            return $class::create()->config()->get('menu_icon_class');
        }

        return (!empty($groupSettings[$group]['icon']) ? $groupSettings[$group]['icon'] : '');
    }

    /**
     * Ensure what we pass to $Children in the include template is accurate. We only
     * want to indicate to it that children should be shown groups declared in config.
     *
     * @return ArrayList
     */
    public function filterChildren(SS_List $children)
    {
        // Only deal with children if we've explicitly instructed our classes as such
        $config = $this->getOwner()->config();
        $groupSettings = $config->get('menu_groups');
        $filtered = ArrayList::create();
        $menuIconStyling = '';
        foreach ($children as $child) {
            foreach ($groupSettings as $group => $candidates) {
                $candidates = str_replace('-', '\\', $candidates['children'] ?? []);
                $class = $child->MenuItem->controller;
                $iconClass = null;
                $menuIcon = LeftAndMain::menu_icon_for_class($class);

                if (!empty($menuIcon)) {
                    $menuIconStyling .= $menuIcon;
                } else {
                    $iconClass = $this->getIcon($group, $class);
                }

                if (in_array($class, $candidates)) {
                    $menuItem = $class::create();
                    $menuItem->setField('ChildTitle', $this->getTitle($group, $class));
                    $menuItem->setField('Code', str_replace('\\', '-', $class));
                    $menuItem->setField('IconClass', $iconClass);
                    $menuItem->setField('HasCSSIcon', strtolower(Convert::raw2htmlname(str_replace('\\', '-', $class))));
                    $menuItem->setField('LinkingMode', $child->LinkingMode);
                    // Carry over the position from the menu_groups config (set in GroupedMainMenu()),
                    // a freshly created controller has none and the sort below would keep menu_priority order
                    $menuItem->setField('SortOrder', $child->SortOrder);
                    $filtered->push($menuItem);
                }
            }
        }

        if ($menuIconStyling) {
            Requirements::customCSS($menuIconStyling);
        }

        return $config->get('menu_groups_alphabetical_sorting') ?
            $filtered->sort('ChildTitle') :
            $filtered->sort('SortOrder');
    }
}
