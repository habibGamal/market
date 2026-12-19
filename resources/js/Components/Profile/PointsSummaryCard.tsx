import { Link } from "@inertiajs/react";
import { ChevronLeft, Sparkles, Star } from "lucide-react";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Card, CardContent } from "@/Components/ui/card";
import type { PointsSummary } from "@/types";

interface PointsSummaryCardProps {
    balance: number;
    summary: PointsSummary;
}

function formatPercent(value: number): string {
    return Number(value).toFixed(2).replace(/\.?0+$/, "");
}

export function PointsSummaryCard({
    balance,
    summary,
}: PointsSummaryCardProps) {
    const safeBalance = Math.max(0, Math.round(Number(balance) || 0));

    return (
        <Card className="overflow-hidden border-0 bg-gradient-to-l from-primary-500 via-primary-600 to-primary-700 text-white shadow-md">
            <CardContent className="p-5">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="space-y-2 text-right">
                        <div className="flex items-center gap-2 text-sm font-medium text-primary-50">
                            <Star className="h-4 w-4 fill-current" />
                            <span>رصيد نقاطك</span>
                        </div>

                        <div className="flex items-baseline gap-2">
                            <span className="text-3xl font-bold tracking-tight">
                                {safeBalance.toLocaleString("en-US")}
                            </span>
                            <span className="text-sm text-primary-100">نقطة</span>
                        </div>

                        <div className="flex flex-wrap items-center gap-2 pt-1">
                            <Badge className="border-white/25 bg-white/15 text-white hover:bg-white/20">
                                النسبة الأساسية: {formatPercent(summary.base_percent)}%
                            </Badge>

                            {summary.active_rules_count > 0 && (
                                <Badge className="border-amber-200/40 bg-amber-400/25 text-white hover:bg-amber-400/30">
                                    <Sparkles className="ml-1 h-3 w-3" />
                                    {summary.active_rules_count} قاعدة خاصة حتى{" "}
                                    {formatPercent(summary.max_percent)}%
                                </Badge>
                            )}
                        </div>
                    </div>

                    <Button
                        asChild
                        variant="secondary"
                        className="w-full bg-white text-primary-700 hover:bg-primary-50 sm:w-auto"
                    >
                        <Link
                            href="/profile/points"
                            className="inline-flex items-center justify-center gap-1"
                        >
                            <span>عرض التفاصيل وطريقة الحساب</span>
                            <ChevronLeft className="h-4 w-4" />
                        </Link>
                    </Button>
                </div>
            </CardContent>
        </Card>
    );
}
