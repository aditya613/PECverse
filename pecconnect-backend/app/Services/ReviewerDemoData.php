<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\AttendanceLog;
use App\Models\AttendanceSubject;
use App\Models\Branch;
use App\Models\CourseClass;
use App\Models\LostAndFoundComment;
use App\Models\LostAndFoundItem;
use App\Models\MarketplaceItem;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Builds the reviewer account and the made-up class it lives in, so a store reviewer sees a working app
 * without seeing any student. Safe to run on every reviewer login.
 */
class ReviewerDemoData
{
    /** Made-up classmates. The .invalid domain is reserved, so no one can ever sign in as them. */
    public const CLASSMATES = [
        'demo.aarav@demo.invalid' => ['name' => 'Aarav (Demo)', 'roll_no' => 'demo001', 'role' => 'cr'],
        'demo.meera@demo.invalid' => ['name' => 'Meera (Demo)', 'roll_no' => 'demo002', 'role' => 'student'],
        'demo.kabir@demo.invalid' => ['name' => 'Kabir (Demo)', 'roll_no' => 'demo003', 'role' => 'student'],
    ];

    public static function provision(): User
    {
        return DB::transaction(function () {
            $branch = Branch::firstOrCreate(['code' => Branch::DEMO_CODE], ['name' => 'Demo Branch']);
            $class = CourseClass::firstOrCreate(['branch_id' => $branch->id], ['year' => 2, 'group_name' => 'CSE Demo']);

            $classmates = collect(self::CLASSMATES)->map(fn (array $details, string $email) => User::updateOrCreate(
                ['email' => $email],
                $details + ['class_id' => $class->id]
            ))->values();

            // An account left over from an earlier version is moved out of its old class here.
            $reviewer = User::updateOrCreate(
                ['email' => User::REVIEWER_EMAIL],
                [
                    'name' => 'App Reviewer',
                    'roll_no' => 'REV001',
                    'role' => 'student',
                    'class_id' => $class->id,
                    'expo_push_token' => null,
                ]
            );

            self::seedClass($class, $classmates[0]);
            self::seedCommunity($classmates[1], $classmates[2]);
            self::seedAttendance($reviewer);

            return $reviewer;
        });
    }

    private static function seedClass(CourseClass $class, User $cr): void
    {
        if (Timetable::where('class_id', $class->id)->doesntExist()) {
            $slots = [
                ['09:00', '10:00', 'Software Engineering', 'L-1'],
                ['10:00', '11:00', 'Computer Networks', 'L-2'],
                ['14:00', '16:00', 'Networks Lab', 'Lab 1'],
            ];

            foreach (range(1, 5) as $day) {
                foreach ($slots as $index => [$start, $end, $subject, $room]) {
                    Timetable::create([
                        'class_id' => $class->id,
                        'type' => 'weekly',
                        'day_of_week' => $day,
                        'period_no' => $index + 1,
                        'start_time' => $start,
                        'end_time' => $end,
                        'subject' => $subject,
                        'teacher' => 'Demo Faculty',
                        'room' => $room,
                    ]);
                }
            }
        }

        if (Announcement::where('class_id', $class->id)->doesntExist()) {
            // Without events: creating an announcement normally sends push notifications.
            Announcement::withoutEvents(fn () => Announcement::create([
                'title' => 'Welcome to the demo class',
                'body' => 'This class uses made-up students and schedules for app review.',
                'class_id' => $class->id,
                'posted_by' => $cr->id,
            ]));
        }
    }

    private static function seedCommunity(User $seller, User $finder): void
    {
        if (MarketplaceItem::where('user_id', $seller->id)->doesntExist()) {
            MarketplaceItem::create([
                'user_id' => $seller->id,
                'title' => 'Engineering drawing kit (demo)',
                'description' => 'Sample listing for app review.',
                'price' => 250,
                'category' => 'academics',
                'condition' => 'good',
                'location' => 'Campus',
            ]);
            MarketplaceItem::create([
                'user_id' => $seller->id,
                'title' => 'Hostel table lamp (demo)',
                'description' => 'Sample listing for app review.',
                'price' => 300,
                'category' => 'hostel',
                'condition' => 'like_new',
                'location' => 'Campus',
            ]);
        }

        if (LostAndFoundItem::where('user_id', $finder->id)->doesntExist()) {
            $found = LostAndFoundItem::create([
                'user_id' => $finder->id,
                'type' => 'found',
                'title' => 'Blue water bottle (demo)',
                'description' => 'Sample post for app review.',
                'location' => 'Library',
                'date_lost_or_found' => today(),
            ]);
            LostAndFoundItem::create([
                'user_id' => $finder->id,
                'type' => 'lost',
                'title' => 'Scientific calculator (demo)',
                'description' => 'Sample post for app review.',
                'location' => 'Lab 1',
                'date_lost_or_found' => today(),
            ]);
            LostAndFoundComment::withoutEvents(fn () => LostAndFoundComment::create([
                'item_id' => $found->id,
                'user_id' => $seller->id,
                'content' => 'Sample comment for app review.',
            ]));
        }
    }

    private static function seedAttendance(User $reviewer): void
    {
        if (AttendanceSubject::where('user_id', $reviewer->id)->exists()) {
            return;
        }

        $subject = AttendanceSubject::create([
            'user_id' => $reviewer->id,
            'name' => 'Software Engineering',
            'target_percentage' => 75,
            'attended_classes' => 12,
            'bunked_classes' => 3,
        ]);

        // Below target, so the app shows its attendance advice
        AttendanceSubject::create([
            'user_id' => $reviewer->id,
            'name' => 'Computer Networks',
            'target_percentage' => 75,
            'attended_classes' => 5,
            'bunked_classes' => 5,
        ]);

        foreach (['attended' => 1, 'bunked' => 2] as $type => $daysAgo) {
            $log = AttendanceLog::create([
                'user_id' => $reviewer->id,
                'attendance_subject_id' => $subject->id,
                'type' => $type,
            ]);
            $log->created_at = now()->subDays($daysAgo);
            $log->save();
        }
    }
}
