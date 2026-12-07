<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace enrol_attributes\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\subsystem_link;

/**
 * Privacy provider tests for enrol_attributes.
 *
 * @package    enrol_attributes
 * @copyright  2026 Université de Lausanne
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {

    /**
     * The metadata links the core subsystems the plugin writes personal data to.
     */
    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('enrol_attributes'));
        $links = [];
        foreach ($collection->get_collection() as $item) {
            $this->assertInstanceOf(subsystem_link::class, $item);
            $links[] = $item->get_name();
        }
        sort($links);
        $this->assertEquals(['core_enrol', 'core_group', 'core_user'], $links);
    }

    /**
     * The plugin stores no user data of its own.
     */
    public function test_get_contexts_for_userid(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->assertEmpty(provider::get_contexts_for_userid($user->id)->get_contextids());
    }
}
