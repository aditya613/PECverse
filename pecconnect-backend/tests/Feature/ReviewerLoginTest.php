<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CourseClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReviewerLoginTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'test-reviewer-code';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['reviewer.enabled' => true, 'reviewer.code' => self::CODE]);
    }

    public function test_login_is_off_by_default(): void
    {
        config(['reviewer' => require config_path('reviewer.php')]);

        // More tries than the rate limit allows: the answer stays 404
        foreach (range(1, 7) as $ignored) {
            $this->postJson('/api/auth/guest', ['code' => self::CODE])->assertNotFound();
        }

        $this->getJson('/api/app-version')->assertJson(['reviewer_login' => false]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_only_clear_yes_values_turn_the_flag_on(): void
    {
        foreach (['true' => true, '1' => true, 'on' => true, 'false' => false, 'off' => false, 'no' => false, '' => false, 'maybe' => false] as $value => $expected) {
            $_SERVER['REVIEWER_LOGIN_ENABLED'] = (string) $value;
            try {
                $this->assertSame($expected, (require config_path('reviewer.php'))['enabled'], "REVIEWER_LOGIN_ENABLED={$value}");
            } finally {
                unset($_SERVER['REVIEWER_LOGIN_ENABLED']);
            }
        }
    }

    public function test_login_stays_off_when_enabled_without_a_code(): void
    {
        foreach (['', '   ', null] as $emptyCode) {
            config(['reviewer.code' => $emptyCode]);
            $this->postJson('/api/auth/guest', ['code' => $emptyCode])->assertNotFound();
        }

        $this->getJson('/api/app-version')->assertJson(['reviewer_login' => false]);
    }

    public function test_wrong_or_missing_code_is_refused(): void
    {
        foreach ([[], ['code' => ''], ['code' => 'wrong'], ['code' => [self::CODE]]] as $body) {
            $this->postJson('/api/auth/guest', $body)->assertForbidden()->assertJsonMissingPath('token');
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_right_code_signs_in_to_the_demo_class(): void
    {
        $this->getJson('/api/app-version')->assertJson(['reviewer_login' => true]);

        $response = $this->postJson('/api/auth/guest', ['code' => self::CODE])
            ->assertOk()
            ->assertJsonPath('user.role', 'student')
            ->assertJsonPath('user.course_class.branch.code', Branch::DEMO_CODE);

        $this->withToken($response->json('token'))->getJson('/api/user/profile')
            ->assertOk()
            ->assertJsonPath('user.email', User::REVIEWER_EMAIL);

        $expiry = User::demo()->where('email', User::REVIEWER_EMAIL)->first()->tokens()->first()->expires_at;
        $this->assertTrue($expiry->between(now()->addDays(6), now()->addDays(8)));
    }

    public function test_signing_in_again_does_not_duplicate_demo_data(): void
    {
        $tables = ['users', 'branches', 'classes', 'timetables', 'announcements', 'marketplace_items', 'lost_and_found_items', 'lost_and_found_comments', 'attendance_subjects'];
        $count = fn () => array_map(fn ($table) => \DB::table($table)->count(), $tables);

        $this->postJson('/api/auth/guest', ['code' => self::CODE])->assertOk();
        $first = $count();
        $this->postJson('/api/auth/guest', ['code' => self::CODE])->assertOk();

        $this->assertNotContains(0, $first);
        $this->assertSame($first, $count());
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->postJson('/api/auth/guest', ['code' => 'wrong'])->assertForbidden();
        }

        $this->postJson('/api/auth/guest', ['code' => self::CODE])->assertTooManyRequests();
    }

    public function test_turning_the_login_off_ends_open_reviewer_sessions(): void
    {
        $token = $this->postJson('/api/auth/guest', ['code' => self::CODE])->json('token');
        config(['reviewer.enabled' => false]);

        $this->withToken($token)->getJson('/api/user/profile')->assertUnauthorized();
    }

    public function test_tokens_issued_by_earlier_versions_no_longer_work(): void
    {
        $token = $this->legacyReviewer()->createToken('guest-token')->plainTextToken;

        $this->withToken($token)->getJson('/api/class/members')->assertUnauthorized();
    }

    public function test_an_account_from_an_earlier_version_is_moved_to_the_demo_class(): void
    {
        $reviewer = $this->legacyReviewer();

        $this->postJson('/api/auth/guest', ['code' => self::CODE])->assertOk()->assertJsonPath('user.id', $reviewer->id);

        $reviewer->refresh();
        $this->assertSame(Branch::DEMO_CODE, $reviewer->courseClass->branch->code);
        $this->assertSame('student', $reviewer->role);
        $this->assertNull($reviewer->expo_push_token);
    }

    public function test_students_tokens_are_unaffected(): void
    {
        config(['reviewer.enabled' => false]);
        $token = User::create(['name' => 'Student', 'email' => 'student@pec.edu.in', 'role' => 'student'])
            ->createToken('MobileAppToken')->plainTextToken;

        $this->withToken($token)->getJson('/api/user/profile')->assertOk();
    }

    public function test_revoke_command_signs_out_only_the_reviewer(): void
    {
        $reviewer = $this->legacyReviewer();
        $reviewer->createToken('guest-token');
        $reviewer->createToken('guest-token');
        $student = User::create(['name' => 'Student', 'email' => 'student@pec.edu.in', 'role' => 'student', 'class_id' => $reviewer->class_id]);
        $student->createToken('MobileAppToken');

        $this->artisan('app:revoke-reviewer-tokens --dry-run')->expectsOutputToContain('would revoke 2 token(s)')->assertSuccessful();
        $this->assertSame(2, $reviewer->tokens()->count());
        $this->assertNotNull($reviewer->refresh()->class_id);

        $this->artisan('app:revoke-reviewer-tokens')->expectsOutputToContain('Revoked 2 token(s)')->assertSuccessful();
        $this->assertSame(0, $reviewer->tokens()->count());
        $this->assertNull($reviewer->refresh()->class_id);
        $this->assertNull($reviewer->expo_push_token);
        $this->assertSame(1, $student->tokens()->count());
        $this->assertNotNull($student->refresh()->class_id);
    }

    public function test_revoke_command_does_nothing_without_a_reviewer_account(): void
    {
        $this->artisan('app:revoke-reviewer-tokens')->expectsOutputToContain('Nothing to revoke')->assertSuccessful();
    }

    /** The account as earlier versions left it: in a real class, possibly with a push token. */
    private function legacyReviewer(): User
    {
        $branch = Branch::create(['name' => 'Computer Science', 'code' => 'CSE']);
        $class = CourseClass::create(['branch_id' => $branch->id, 'year' => 2, 'group_name' => 'CSE - G1']);

        return User::create([
            'name' => 'App Reviewer',
            'email' => User::REVIEWER_EMAIL,
            'roll_no' => 'REV001',
            'role' => 'cr',
            'class_id' => $class->id,
            'expo_push_token' => 'ExponentPushToken[old]',
        ]);
    }
}
