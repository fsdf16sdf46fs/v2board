<?php

namespace App\Console\Commands;

use App\Models\Plan;
use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ResetTraffic extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:traffic';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '流量清空';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $this->builder = User::where('expired_at', '!=', NULL)
            ->where('expired_at', '>', time());
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        ini_set('memory_limit', -1);
        $resetMethods = Plan::select(
            DB::raw("GROUP_CONCAT(`id`) as plan_ids"),
            DB::raw("reset_traffic_method as method")
        )
            ->groupBy('reset_traffic_method')
            ->get()
            ->toArray();
        foreach ($resetMethods as $resetMethod) {
            $planIds = explode(',', $resetMethod['plan_ids']);
            switch (true) {
                case ($resetMethod['method'] === NULL): {
                    $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                    $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                    switch ((int)$resetTrafficMethod) {
                        // month first day
                        case 0:
                            $this->resetByMonthFirstDay($builder);
                            break;
                        // expire day
                        case 1:
                            $this->resetByExpireDay($builder);
                            break;
                        // no action
                        case 2:
                            break;
                        // year first day
                        case 3:
                            $this->resetByYearFirstDay($builder);
                            break;
                        // year expire day
                        case 4:
                            $this->resetByExpireYear($builder);
                    }
                    break;
                }
                case ($resetMethod['method'] === 0): {
                    $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                    $this->resetByMonthFirstDay($builder);
                    break;
                }
                case ($resetMethod['method'] === 1): {
                    $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                    $this->resetByExpireDay($builder);
                    break;
                }
                case ($resetMethod['method'] === 2): {
                    break;
                }
                case ($resetMethod['method'] === 3): {
                    $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                    $this->resetByYearFirstDay($builder);
                    break;
                }
                case ($resetMethod['method'] === 4): {
                    $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                    $this->resetByExpireYear($builder);
                    break;
                }
            }
        }
    }

    private function resetByExpireYear($builder):void
    {
        $today = date('m-d');
        // 到期日是 2 月 29 日的，平年在 2 月 28 日重置，否则平年整年都不重置
        $isFeb28OfCommonYear = $today === '02-28' && !date('L');
        $users = [];
        foreach ($builder->get() as $item) {
            $expireDay = date('m-d', $item->expired_at);
            if ($expireDay !== $today && !($isFeb28OfCommonYear && $expireDay === '02-29')) continue;
            // 到期当天不重置（与按月重置一致）：今天就到期，续费时会按新周期清零
            if (date('Y', $item->expired_at) === date('Y')) continue;
            if ($this->cycleJustStarted($item, 365)) continue;
            $users[] = $item->id;
        }
        User::whereIn('id', $users)->update([
            'u' => 0,
            'd' => 0,
            'cycle_started_at' => time()
        ]);
    }

    /**
     * 本流量周期开始还不满 $minDays 天（月 28 / 年 365，取最短的一个周期）。
     *
     * cycle_started_at 记录最近一次「按周期」清零：订单开通新周期（OrderService::buyByPeriod）和这里按到期日的清零。
     * 重置包不算，不改它。按到期日重置的日期跟着到期日走，而赠送天数、月底 +1 month 溢出都会挪动到期日：
     *   - 新购/变更送 N 天：开通时已清零，第 N 天又碰上到期日对应的日期；
     *   - 两次重置之间提前续费送 N 天：重置日从 4 号挪到 14 号，离上次清零才 10 天又清零。
     * 这两种都只是周期被拉长，不该多给一份流量。字段为 NULL（老数据）时不跳过，行为同以前。
     */
    private function cycleJustStarted($user, int $minDays): bool
    {
        if (!$user->cycle_started_at) return false;
        $startDay = strtotime(date('Y-m-d', $user->cycle_started_at));
        return strtotime('today') - $startDay < $minDays * 86400;
    }

    private function resetByYearFirstDay($builder):void
    {
        if ((string)date('md') === '0101') {
            $builder->update([
                'u' => 0,
                'd' => 0
            ]);
        }
    }

    private function resetByMonthFirstDay($builder):void
    {
        if ((string)date('d') === '01') {
            $builder->update([
                'u' => 0,
                'd' => 0
            ]);
        }
    }

    private function resetByExpireDay($builder):void
    {
        $lastDay = date('d', strtotime('last day of +0 months'));
        $today = date('d');
        $users = [];
        foreach ($builder->get() as $item) {
            $expireDay = date('d', $item->expired_at);
            // 到期日是 29/30/31 号的，在没有这一天的月份于月末最后一天重置
            if ($expireDay !== $today && !($today === $lastDay && $expireDay >= $lastDay)) continue;
            // 到期当月不重置：本月就到期，续费时会按新周期清零
            if (date('Y-m', $item->expired_at) === date('Y-m')) continue;
            if ($this->cycleJustStarted($item, 28)) continue;
            $users[] = $item->id;
        }
        User::whereIn('id', $users)->update([
            'u' => 0,
            'd' => 0,
            'cycle_started_at' => time()
        ]);
    }
}
