<?php

namespace App\Console\Commands;

use App\Models\CourseClass;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('app:revoke-reviewer-tokens {--dry-run : Show what would change without changing it}')]
#[Description('Sign the store reviewer account out everywhere and detach it from any class')]
class RevokeReviewerTokens extends Command
{
    public function handle(): int
    {
        $reviewer = User::where('email', User::REVIEWER_EMAIL)->first();

        if (!$reviewer) {
            $this->info('No reviewer account exists. Nothing to revoke.');
            return self::SUCCESS;
        }

        $tokenCount = $reviewer->tokens()->count();

        if ($this->option('dry-run')) {
            $this->info("Dry run: would revoke {$tokenCount} token(s) for user #{$reviewer->id} and detach it from class #" . ($reviewer->class_id ?? 'none') . '.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($reviewer) {
            $reviewer->tokens()->delete();
            CourseClass::where('cr_user_id', $reviewer->id)->update(['cr_user_id' => null]);

            // The next reviewer login puts the account back in the demo class.
            $reviewer->update(['role' => 'student', 'class_id' => null, 'expo_push_token' => null]);
        });

        $this->info("Revoked {$tokenCount} token(s) for user #{$reviewer->id} and detached it from its class.");

        return self::SUCCESS;
    }
}
