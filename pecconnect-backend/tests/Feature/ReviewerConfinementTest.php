<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AttendanceLog;
use App\Models\AttendanceSubject;
use App\Models\Branch;
use App\Models\CourseClass;
use App\Models\Holiday;
use App\Models\LostAndFoundComment;
use App\Models\LostAndFoundItem;
use App\Models\MarketplaceItem;
use App\Models\Note;
use App\Models\SeniorAdvice;
use App\Models\SeniorQuestion;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Every real record below has id 1 and contains MARKER, so a leak or a change is easy to spot.
 */
class ReviewerConfinementTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'REALSTUDENT';

    private User $student;
    private string $reviewerToken;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        config(['reviewer.enabled' => true, 'reviewer.code' => 'test-reviewer-code']);

        $this->seedRealData();
        $this->reviewerToken = $this->postJson('/api/auth/guest', ['code' => 'test-reviewer-code'])->assertOk()->json('token');
    }

    public function test_no_signed_in_route_shows_or_changes_real_data(): void
    {
        $before = $this->realRecords();
        $payload = [
            'class_id' => 1, 'title' => 'x', 'subject' => 'x', 'body' => 'x', 'description' => 'x', 'content' => 'x',
            'answer' => 'x', 'reason' => 'x', 'message' => 'x', 'name' => 'x', 'token' => 'ExponentPushToken[x]',
            'category' => 'others', 'condition' => 'good', 'price' => 1, 'status' => 'sold', 'type' => 'lost',
            'date' => '2026-12-01', 'date_lost_or_found' => '2026-12-01', 'file_url' => 'https://example.com/x',
            'start_time' => '09:00', 'end_time' => '10:00', 'mess_id' => 1, 'timetable_id' => 1, 'branch_id' => 1,
        ];

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (!in_array('auth:sanctum', $route->gatherMiddleware(), true) || $route->uri() === 'api/auth/logout') {
                continue;
            }

            $method = $route->methods()[0];
            $uri = '/' . preg_replace('/\{\w+\}/', '1', $route->uri());
            $response = $this->asReviewer($method, $uri, $payload);

            $this->assertStringNotContainsString(self::MARKER, $response->getContent(), "{$method} {$uri} showed real data");
            $this->assertLessThan(500, $response->status(), "{$method} {$uri} failed: " . $response->getContent());
            $this->assertSame($before, $this->realRecords(), "{$method} {$uri} changed real data");
            $checked++;
        }

        $this->assertGreaterThan(40, $checked);
        Http::assertNothingSent();
    }

    public function test_routes_that_reach_other_people_are_refused(): void
    {
        foreach ([
            ['GET', '/api/senior-advice/questions/pending'],
            ['POST', '/api/senior-advice/questions/1/answer'],
            ['DELETE', '/api/senior-advice/1'],
            ['POST', '/api/user/push-token'],
            ['POST', '/api/announcements'],
            ['POST', '/api/notes'],
            ['POST', '/api/notes/1/download'],
            ['POST', '/api/timetables'],
        ] as [$method, $uri]) {
            $this->asReviewer($method, $uri)->assertForbidden();
        }
    }

    public function test_real_items_cannot_be_opened_by_id(): void
    {
        foreach ([
            ['GET', '/api/marketplace/1'],
            ['POST', '/api/marketplace/1/report'],
            ['GET', '/api/lost-and-found/1'],
            ['GET', '/api/lost-and-found/1/comments'],
            ['POST', '/api/lost-and-found/1/comments'],
            ['POST', '/api/lost-and-found/1/report'],
        ] as [$method, $uri]) {
            $this->asReviewer($method, $uri, ['reason' => 'x', 'content' => 'x'])->assertNotFound();
        }
    }

    public function test_reviewer_cannot_move_to_a_real_class(): void
    {
        $this->asReviewer('PUT', '/api/user/class', ['class_id' => 1])->assertUnprocessable();

        $demoClassId = $this->asReviewer('GET', '/api/classes')->assertJsonCount(1)->json('0.id');
        $this->asReviewer('PUT', '/api/user/class', ['class_id' => $demoClassId])->assertOk();
    }

    public function test_reviewer_is_refused_if_the_account_ends_up_in_a_real_class(): void
    {
        User::where('email', User::REVIEWER_EMAIL)->update(['class_id' => 1]);

        $this->asReviewer('GET', '/api/class/members')->assertForbidden();
    }

    public function test_reviewer_sees_a_working_demo_app(): void
    {
        $this->asReviewer('GET', '/api/class/members')->assertOk()->assertJsonPath('stats.total_enrolled', 4);
        $this->asReviewer('GET', '/api/timetables?v=2')->assertOk()->assertJsonCount(15, 'classes');
        $this->asReviewer('GET', '/api/announcements')->assertOk()->assertJsonCount(1);
        $this->asReviewer('GET', '/api/attendance')->assertOk()->assertJsonCount(2);
        $this->asReviewer('GET', '/api/marketplace')->assertOk()->assertJsonCount(2, 'data');
        $this->asReviewer('GET', '/api/lost-and-found')->assertOk()->assertJsonCount(2, 'data');
        $foundId = LostAndFoundItem::where('title', 'like', 'Blue water bottle%')->value('id');
        $this->asReviewer('GET', "/api/lost-and-found/{$foundId}/comments")->assertOk()->assertJsonCount(1, 'comments');
    }

    public function test_reviewer_posts_stay_out_of_students_feeds(): void
    {
        $listingId = $this->asReviewer('POST', '/api/marketplace', [
            'title' => 'Reviewer listing', 'description' => 'x', 'price' => 1, 'category' => 'others', 'condition' => 'good',
        ])->assertCreated()->json('item.id');
        $itemId = $this->asReviewer('POST', '/api/lost-and-found', [
            'type' => 'lost', 'title' => 'Reviewer item', 'description' => 'x', 'date_lost_or_found' => '2026-12-01',
        ])->assertCreated()->json('item.id');

        $this->asReviewer('GET', '/api/marketplace')->assertJsonCount(3, 'data');
        $this->asReviewer('GET', '/api/lost-and-found')->assertJsonCount(3, 'data');

        $this->asStudent('GET', '/api/marketplace?status=all')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 1);
        $this->asStudent('GET', '/api/lost-and-found')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 1);
        $this->asStudent('GET', "/api/marketplace/{$listingId}")->assertNotFound();
        $this->asStudent('GET', "/api/lost-and-found/{$itemId}")->assertNotFound();
    }

    public function test_comments_left_by_students_on_an_old_reviewer_post_are_hidden(): void
    {
        $reviewerId = User::where('email', User::REVIEWER_EMAIL)->value('id');
        $item = LostAndFoundItem::create([
            'user_id' => $reviewerId, 'type' => 'lost', 'title' => 'Old post', 'description' => 'x', 'date_lost_or_found' => '2026-12-01',
        ]);
        LostAndFoundComment::create(['item_id' => $item->id, 'user_id' => $this->student->id, 'content' => self::MARKER]);

        $this->asReviewer('GET', "/api/lost-and-found/{$item->id}/comments")->assertOk()->assertJsonCount(0, 'comments');
    }

    public function test_reviewer_cannot_upload_files(): void
    {
        Storage::fake('public');

        foreach (['/api/marketplace', '/api/lost-and-found'] as $uri) {
            $this->forgetUser()->withToken($this->reviewerToken)
                ->post($uri, ['title' => 'x', 'image' => UploadedFile::fake()->create('photo.jpg', 10)], ['Accept' => 'application/json'])
                ->assertForbidden();
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_students_never_see_the_demo_class_and_keep_their_access(): void
    {
        $demoClassId = CourseClass::whereHas('branch', fn ($q) => $q->where('code', Branch::DEMO_CODE))->value('id');

        $this->asStudent('GET', '/api/branches')->assertOk()->assertJsonCount(1)->assertJsonPath('0.code', 'CSE');
        $this->asStudent('GET', '/api/classes')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', 1);
        $this->asStudent('PUT', '/api/user/class', ['class_id' => $demoClassId])->assertUnprocessable();
        $this->asStudent('PUT', '/api/user/class', ['class_id' => 1])->assertOk();
        $this->asStudent('GET', '/api/class/members')->assertOk()->assertJsonPath('stats.total_enrolled', 1);
        $this->asStudent('GET', '/api/announcements')->assertOk()->assertJsonCount(3);
        $this->asStudent('GET', '/api/lost-and-found/1/comments')->assertOk()->assertJsonCount(1, 'comments');
        $this->asStudent('GET', '/api/marketplace/1')->assertOk()->assertJsonPath('is_owner', true);
        $this->asStudent('PATCH', '/api/marketplace/1/status', ['status' => 'sold'])->assertOk();
        $this->asStudent('PUT', '/api/lost-and-found/1/resolve')->assertOk();
    }

    private function asReviewer(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->forgetUser()->withToken($this->reviewerToken)->json($method, $uri, $data);
    }

    private function asStudent(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->forgetUser()->withToken($this->student->createToken('MobileAppToken')->plainTextToken)->json($method, $uri, $data);
    }

    /** Guards remember their user between requests in one test. */
    private function forgetUser(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function realRecords(): array
    {
        $records = [];
        foreach ([
            'users', 'classes', 'timetables', 'holidays', 'announcements', 'notes', 'attendance_subjects', 'attendance_logs',
            'lost_and_found_items', 'lost_and_found_comments', 'marketplace_items', 'senior_questions', 'senior_advices',
        ] as $table) {
            $records[$table] = (array) DB::table($table)->find(1);
        }
        $records['comments on the real item'] = DB::table('lost_and_found_comments')->where('item_id', 1)->count();
        $records['reports on the real item'] = DB::table('lost_and_found_reports')->where('item_id', 1)->count();
        $records['reports on the real listing'] = DB::table('marketplace_reports')->where('marketplace_item_id', 1)->count();
        $records['advice cards'] = DB::table('senior_advices')->count();

        return $records;
    }

    private function seedRealData(): void
    {
        $m = self::MARKER;
        $branch = Branch::create(['name' => "Computer Science {$m}", 'code' => 'CSE']);
        $class = CourseClass::create(['branch_id' => $branch->id, 'year' => 2, 'group_name' => "CSE {$m}"]);
        $this->student = User::create([
            'name' => $m, 'email' => "{$m}@pec.edu.in", 'roll_no' => $m, 'role' => 'cr', 'class_id' => $class->id,
            'expo_push_token' => "ExponentPushToken[{$m}]",
        ]);
        $by = ['user_id' => $this->student->id];

        Timetable::create(['class_id' => $class->id, 'type' => 'weekly', 'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'subject' => $m]);
        Holiday::create(['class_id' => $class->id, 'date' => '2026-12-25', 'reason' => $m, 'declared_by' => $this->student->id]);
        Announcement::withoutEvents(function () use ($m, $class, $branch) {
            $post = ['title' => $m, 'body' => $m, 'posted_by' => $this->student->id];
            Announcement::create($post);
            Announcement::create($post + ['branch_id' => $branch->id]);
            Announcement::create($post + ['class_id' => $class->id]);
        });
        Note::create(['title' => $m, 'subject' => $m, 'class_id' => $class->id, 'uploaded_by' => $this->student->id, 'file_url' => "https://example.com/{$m}"]);
        $subject = AttendanceSubject::create($by + ['name' => $m]);
        AttendanceLog::create($by + ['attendance_subject_id' => $subject->id, 'type' => 'attended']);
        $item = LostAndFoundItem::create($by + ['type' => 'lost', 'title' => $m, 'description' => $m, 'date_lost_or_found' => '2026-12-01']);
        LostAndFoundComment::create($by + ['item_id' => $item->id, 'content' => $m]);
        MarketplaceItem::create($by + ['title' => $m, 'description' => $m, 'price' => 1, 'contact_phone' => $m]);
        SeniorQuestion::create(['question' => $m, 'device_id' => $m, 'status' => 'pending']);
        SeniorAdvice::create(['title' => $m, 'content' => $m, 'category' => 'x', 'author_name' => $m, 'author_batch' => $m]);
    }
}
