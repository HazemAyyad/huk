<?php

namespace App\Services\Association;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AssociationEventReport
{
    public const STATUSES = [
        'all_invitations' => 'كل الدعوات',
        'invitation' => 'الدعوات القائمة',
        'opened' => 'تمت قراءة الدعوة',
        'not_opened' => 'لم تسجل قراءة الدعوة',
        'receipt_confirmed' => 'تم تأكيد استلام الدعوة',
        'receipt_unconfirmed' => 'لم يؤكد استلام الدعوة',
        'will_attend' => 'أكد الحضور المتوقع',
        'no_response' => 'لم يرد على الدعوة',
        'excused' => 'معتذر',
        'withdrawn' => 'دعوة مسحوبة',
        'attended' => 'تم الحضور',
        'not_attended' => 'لم يحضر',
        'received' => 'تم تسليم المساعدة',
        'not_received' => 'لم يستلم المساعدة',
    ];

    public const STATE_COLUMNS = [
        'opened_at', 'receipt_confirmed_at', 'response', 'responded_at', 'withdrawn_at',
    ];

    public function filter(Builder $query, string $status): void
    {
        $query->whereNull('message_logs.deleted_by');
        if ($status === 'received') {
            $query->where('message_logs.message_type', 'received')->whereIn('message_logs.delivery_status', ['sent', 'manual']);
            return;
        }
        if ($status === 'attended') {
            $query->whereNotNull('message_logs.attended_at');
            return;
        }

        $query->where('message_logs.message_type', 'invitation')->whereIn('message_logs.delivery_status', ['sent', 'manual']);
        if ($status === 'all_invitations') {
            return;
        }

        $hasStates = Schema::hasTable('association_invitation_states');
        $states = $hasStates ? DB::table('association_invitation_states')->select('message_log_id') : null;
        if ($status === 'withdrawn') {
            $query->whereIn('message_logs.id', $states ? (clone $states)->whereNotNull('withdrawn_at') : []);
            return;
        }
        if ($states) {
            $query->whereNotIn('message_logs.id', (clone $states)->whereNotNull('withdrawn_at'));
        }
        if ($status === 'excused') {
            $query->where(function ($items) use ($states): void {
                $items->whereNotNull('message_logs.excused_at');
                if ($states) {
                    $items->orWhereIn('message_logs.id', (clone $states)->where('response', 'declined'));
                }
            });
            return;
        }

        if (in_array($status, ['opened', 'not_opened', 'receipt_confirmed', 'receipt_unconfirmed'], true)) {
            $column = in_array($status, ['opened', 'not_opened'], true) ? 'opened_at' : 'receipt_confirmed_at';
            $matching = $states ? (clone $states)->whereNotNull($column) : [];
            if ($column === 'opened_at' && Schema::hasTable('association_notification_recipients')) {
                $notification = $this->notificationOpening()->selectRaw('1');
                if ($status === 'opened') {
                    $query->where(fn ($items) => $items->whereIn('message_logs.id', $matching)->orWhereExists($notification));
                } else {
                    $query->whereNotIn('message_logs.id', $matching)->whereNotExists($notification);
                }
                return;
            }
            if (in_array($status, ['opened', 'receipt_confirmed'], true)) {
                $query->whereIn('message_logs.id', $matching);
            } else {
                $query->whereNotIn('message_logs.id', $matching);
            }
            return;
        }

        $query->whereNull('message_logs.excused_at');
        if ($states) {
            $query->whereNotIn('message_logs.id', (clone $states)->where('response', 'declined'));
        }
        if ($status === 'will_attend') {
            $query->whereIn('message_logs.id', $states ? (clone $states)->where('response', 'will_attend') : []);
        } elseif ($status === 'no_response' && $states) {
            $query->whereNotIn('message_logs.id', (clone $states)->whereNotNull('response'));
        } elseif (in_array($status, ['not_attended', 'not_received'], true)) {
            $query->whereNotExists(function ($confirmation) use ($status): void {
                $confirmation->selectRaw('1')->from('message_logs as confirmation')
                    ->whereColumn('confirmation.event_id', 'message_logs.event_id')
                    ->whereColumn('confirmation.telegram_user_id', 'message_logs.telegram_user_id')
                    ->whereNull('confirmation.deleted_at')->whereNull('confirmation.deleted_by');
                if (Schema::hasTable('association_deleted_records')) {
                    $confirmation->whereNotIn('confirmation.id', DB::table('association_deleted_records')
                        ->whereIn('module', ['message-log', 'invitations'])->select('record_id'));
                }
                if ($status === 'not_attended') {
                    $confirmation->whereNotNull('confirmation.attended_at');
                } else {
                    $confirmation->where('confirmation.message_type', 'received')->whereIn('confirmation.delivery_status', ['sent', 'manual']);
                }
            });
        }
    }

    public function addStateColumns(Builder $query): void
    {
        $hasStates = Schema::hasTable('association_invitation_states');
        foreach (self::STATE_COLUMNS as $column) {
            if ($hasStates) {
                $state = DB::table('association_invitation_states')->select($column)->whereColumn('message_log_id', 'message_logs.id');
                if ($column === 'opened_at' && Schema::hasTable('association_notification_recipients')) {
                    $notification = $this->notificationOpening()->selectRaw('MIN(recipients.opened_at)');
                    $query->selectRaw('COALESCE(('.$state->toSql().'), ('.$notification->toSql().')) as opened_at',
                        [...$state->getBindings(), ...$notification->getBindings()]);
                } else {
                    $query->addSelect([$column => $state]);
                }
            } else {
                $query->selectRaw('NULL as '.$column);
            }
        }
    }

    private function notificationOpening(): \Illuminate\Database\Query\Builder
    {
        // Only the original invitation message counts, not its reminders or withdrawal notice.
        return DB::table('association_notification_recipients as recipients')
            ->join('association_notifications as notifications', 'notifications.id', '=', 'recipients.notification_id')
            ->join('app_accounts as accounts', 'accounts.id', '=', 'recipients.account_id')
            ->join('users', 'users.id', '=', 'accounts.user_id')
            ->whereColumn('users.telegram_user_id', 'message_logs.telegram_user_id')
            ->whereColumn('notifications.link->id', 'message_logs.event_id')
            ->whereColumn('notifications.link->invitation_id', 'message_logs.id')
            ->where('notifications.link->type', 'event')
            ->whereNull('notifications.link->notice')
            ->whereNotNull('recipients.opened_at');
    }
}
