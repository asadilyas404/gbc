<?php

namespace Tests\Unit;

use App\Models\Food;
use App\Services\OptionAddonAssignment;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class OptionAddonAssignmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('config', new Repository(['app' => ['locale' => 'en']]));
        $app->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $app));
        $guard = Mockery::mock();
        $guard->shouldReceive('check')->andReturn(false);
        $guard->shouldReceive('user')->andReturn(null);
        $auth = Mockery::mock(AuthFactory::class);
        $auth->shouldReceive('guard')->andReturn($guard);
        $app->instance(AuthFactory::class, $auth);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $db = new Manager($app);
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->bootEloquent();
        DB::swap($db->getDatabaseManager());
        DB::statement('CREATE TABLE add_ons (id INTEGER PRIMARY KEY, status INTEGER)');
        DB::statement('CREATE TABLE options_list (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE food_option_addons (option_list_id INTEGER, addon_id INTEGER,
            created_at TEXT, updated_at TEXT, PRIMARY KEY(option_list_id, addon_id))');
        DB::statement('INSERT INTO add_ons VALUES (1,1),(2,1),(3,0)');
        DB::statement('INSERT INTO options_list VALUES (10),(11),(12)');
        DB::statement('INSERT INTO food_option_addons VALUES (10,1,NULL,NULL)');
    }

    public function test_only_selected_options_gain_the_addon_once_and_pos_reads_it()
    {
        $service = new OptionAddonAssignment();
        $this->assertSame(2, $service->assign(2, [10, 11]));
        $this->assertSame(0, $service->assign(2, [10, 11]));
        $this->assertSame(3, DB::table('food_option_addons')->count());
        $food = new Food();
        $food->setRelation('newVariations', collect())->setRelation('newVariationOptions', collect());
        $json = '[{"values":[{"options_list_id":10},{"options_list_id":11},{"options_list_id":12}]}]';
        $values = json_decode($food->getVariationsAttribute($json), true)[0]['values'];
        $this->assertEqualsCanonicalizing([1, 2], $values[0]['addon_ids']);
        $this->assertSame([2], $values[1]['addon_ids']);
        $this->assertSame([], $values[2]['addon_ids']);
    }

    public function test_remove_only_unlinks_selected_pairs_and_does_not_restore_stale_ids()
    {
        $service = new OptionAddonAssignment();
        $service->assign(2, [10, 11, 12]);
        DB::statement('CREATE TABLE options_list_addons (options_list_id INTEGER, addon_id INTEGER)');
        DB::statement('INSERT INTO options_list_addons VALUES (11,2)');
        $this->assertSame(2, $service->remove(2, [10, 11]));
        $this->assertSame(0, $service->remove(2, [10, 11]));
        $this->assertTrue(DB::table('add_ons')->where('id', 2)->exists());
        $food = new Food();
        $food->setRelation('newVariations', collect())->setRelation('newVariationOptions', collect());
        $json = '[{"values":[{"options_list_id":10},{"options_list_id":11,"addon_ids":[2]},{"options_list_id":12}]}]';
        $values = json_decode($food->getVariationsAttribute($json), true)[0]['values'];
        $this->assertSame([[1], [], [2]], array_column($values, 'addon_ids'));
    }

    public function test_one_save_adds_and_removes_only_changed_links()
    {
        $service = new OptionAddonAssignment();
        $service->assign(1, [12]);
        $service->assign(2, [10]);
        $this->assertSame(2, $service->saveChanges(1, ['11'], ['10']));
        $this->assertSame(0, $service->saveChanges(1, ['11'], ['10']));
        $this->assertEqualsCanonicalizing([11, 12], DB::table('food_option_addons')
            ->where('addon_id', 1)->pluck('option_list_id')->all());
        $this->assertTrue(DB::table('food_option_addons')->where('addon_id', 2)->where('option_list_id', 10)->exists());
    }

    public function test_conflicting_changes_are_rejected()
    {
        $this->expectException(ValidationException::class);
        (new OptionAddonAssignment())->saveChanges(1, ['10'], [10]);
    }

    public function test_inactive_addon_can_be_unlinked()
    {
        DB::statement('INSERT INTO food_option_addons VALUES (11,3,NULL,NULL)');
        $this->assertSame(1, (new OptionAddonAssignment())->remove(3, [11]));
    }

    public function test_removal_rolls_back_when_an_option_is_missing_in_a_later_chunk()
    {
        foreach (range(13, 209) as $id) {
            DB::table('options_list')->insert(['id' => $id]);
        }
        try {
            (new OptionAddonAssignment())->remove(1, range(10, 210));
            $this->fail('Expected invalid option');
        } catch (ValidationException $e) {
            $this->assertTrue(DB::table('food_option_addons')->where('option_list_id', 10)->where('addon_id', 1)->exists());
        }
    }

    public function test_invalid_option_in_later_chunk_rolls_back_all_links()
    {
        foreach (range(13, 410) as $id) {
            DB::table('options_list')->insert(['id' => $id]);
        }
        try {
            (new OptionAddonAssignment())->assign(2, range(10, 411));
            $this->fail('Expected invalid option');
        } catch (ValidationException $e) {
            $this->assertSame(1, DB::table('food_option_addons')->count());
        }
    }

    public function test_inactive_addon_is_rejected()
    {
        $this->expectException(ValidationException::class);
        (new OptionAddonAssignment())->assign(3, [10]);
    }
}
