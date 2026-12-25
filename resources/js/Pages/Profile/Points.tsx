import { Head, Link } from "@inertiajs/react";
import {
    ArrowDownLeft,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    FolderOpen,
    History,
    Info,
    Sparkles,
    Star,
    Tag,
    TrendingDown,
    TrendingUp,
} from "lucide-react";
import { EmptyState } from "@/Components/EmptyState";
import { PaginationLoadMore } from "@/Components/Products/PaginationLoadMore";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card";
import { FallbackImage } from "@/Components/ui/fallback-image";
import { PageTitle } from "@/Components/ui/page-title";
import { Separator } from "@/Components/ui/separator";
import { Skeleton } from "@/Components/ui/skeleton";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import type {
    PageProps,
    Pagination,
    PointsCalculationRules,
    PointsStats,
    PointsTransaction,
    PointsTransactionType,
    RatingPointsRuleDisplay,
} from "@/types";

interface PointsPageProps extends Record<string, unknown> {
    balance: number;
    stats: PointsStats;
    rules: PointsCalculationRules;
    transactions: PointsTransaction[];
    pagination: Pagination<PointsTransaction>["pagination"];
}

const TRANSACTION_BADGE_CLASSES: Record<PointsTransactionType, string> = {
    order_earned: "border-green-200 bg-green-50 text-green-700",
    order_cancelled: "border-red-200 bg-red-50 text-red-700",
    order_returned: "border-amber-200 bg-amber-50 text-amber-700",
    return_removed: "border-blue-200 bg-blue-50 text-blue-700",
    manual_adjustment: "border-gray-200 bg-gray-100 text-gray-700",
};

function formatPercent(value: number): string {
    return Number(value).toFixed(2).replace(/\.?0+$/, "");
}

function formatDate(isoDate: string | null): string {
    if (!isoDate) return "";

    try {
        return new Intl.DateTimeFormat("ar-EG", {
            dateStyle: "medium",
            timeStyle: "short",
            timeZone: "Africa/Cairo",
        }).format(new Date(isoDate));
    } catch {
        return isoDate;
    }
}

function formatShortDate(isoDate: string | null): string {
    if (!isoDate) return "";

    try {
        return new Intl.DateTimeFormat("ar-EG", {
            dateStyle: "medium",
            timeZone: "Africa/Cairo",
        }).format(new Date(isoDate));
    } catch {
        return isoDate;
    }
}

function TransactionSkeleton() {
    return (
        <Card className="mt-3">
            <CardContent className="space-y-3 p-4">
                <div className="flex items-center justify-between">
                    <Skeleton className="h-5 w-28" />
                    <Skeleton className="h-6 w-16" />
                </div>
                <Skeleton className="h-4 w-3/4" />
                <div className="flex items-center justify-between">
                    <Skeleton className="h-4 w-24" />
                    <Skeleton className="h-4 w-28" />
                </div>
            </CardContent>
        </Card>
    );
}

interface RuleCardProps {
    rule: RatingPointsRuleDisplay;
    kind: "brand" | "category";
}

function RuleCard({ rule, kind }: RuleCardProps) {
    const isExcluded = Number(rule.points_percent) === 0;
    const FallbackIcon = kind === "brand" ? Tag : FolderOpen;

    return (
        <Link href={rule.href} className="block h-full group">
            <Card className="h-full transition-all hover:border-primary-300 hover:shadow-sm">
                <CardContent className="flex h-full flex-col justify-between gap-3 p-4 text-right">
                    <div className="flex items-center gap-3">
                        {rule.image ? (
                            <FallbackImage
                                src={rule.image}
                                alt={rule.name}
                                className="h-12 w-12 shrink-0 rounded-lg border border-border object-cover"
                            />
                        ) : (
                            <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                                <FallbackIcon className="h-5 w-5" />
                            </div>
                        )}

                        <div className="min-w-0 flex-1">
                            <h4 className="truncate font-semibold text-secondary-900 group-hover:text-primary-600 transition-colors">
                                {rule.name}
                            </h4>
                            <Badge
                                variant={isExcluded ? "secondary" : "default"}
                                className={
                                    isExcluded
                                        ? "mt-1 border-red-200 bg-red-50 text-red-700 hover:bg-red-50"
                                        : "mt-1 bg-primary-100 text-primary-800 hover:bg-primary-100"
                                }
                            >
                                {isExcluded
                                    ? "غير مشمول (0%)"
                                    : `${formatPercent(rule.points_percent)}%`}
                            </Badge>
                        </div>
                    </div>

                    {(rule.description || rule.ends_at) && (
                        <div className="space-y-1 text-xs text-muted-foreground">
                            {rule.description && (
                                <p className="line-clamp-2">{rule.description}</p>
                            )}
                            {rule.ends_at && (
                                <p>سارية حتى {formatShortDate(rule.ends_at)}</p>
                            )}
                        </div>
                    )}

                    <div className="flex items-center justify-end gap-1 text-xs font-medium text-primary-600">
                        <span>تصفح المنتجات</span>
                        <ChevronLeft className="h-3.5 w-3.5" />
                    </div>
                </CardContent>
            </Card>
        </Link>
    );
}

interface TransactionCardProps {
    transaction: PointsTransaction;
}

function TransactionCard({ transaction }: TransactionCardProps) {
    const isPositive = transaction.points > 0;
    const isNegative = transaction.points < 0;
    const badgeClass =
        TRANSACTION_BADGE_CLASSES[transaction.type] ??
        TRANSACTION_BADGE_CLASSES.manual_adjustment;

    return (
        <Card>
            <CardContent className="space-y-3 p-4 text-right">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <div
                            className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full ${
                                isPositive
                                    ? "bg-green-50 text-green-600"
                                    : isNegative
                                    ? "bg-red-50 text-red-600"
                                    : "bg-gray-100 text-gray-600"
                            }`}
                        >
                            {isPositive ? (
                                <ArrowUpRight className="h-4 w-4" />
                            ) : isNegative ? (
                                <ArrowDownLeft className="h-4 w-4" />
                            ) : (
                                <Star className="h-4 w-4" />
                            )}
                        </div>

                        <div>
                            <Badge variant="outline" className={badgeClass}>
                                {transaction.type_label}
                            </Badge>
                            {transaction.created_at && (
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {formatDate(transaction.created_at)}
                                </p>
                            )}
                        </div>
                    </div>

                    <div
                        className={`rounded-full px-3 py-1 text-sm font-bold ${
                            isPositive
                                ? "bg-green-50 text-green-700"
                                : isNegative
                                ? "bg-red-50 text-red-700"
                                : "bg-gray-100 text-gray-700"
                        }`}
                    >
                        {isPositive ? `+${transaction.points}` : transaction.points}{" "}
                        نقطة
                    </div>
                </div>

                {transaction.description && (
                    <p className="text-sm text-secondary-700">
                        {transaction.description}
                    </p>
                )}

                <Separator />

                <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                    <span>
                        الرصيد بعد العملية:{" "}
                        <strong className="text-secondary-900">
                            {transaction.balance_after.toLocaleString("en-US")}{" "}
                            نقطة
                        </strong>
                    </span>

                    {transaction.order_id !== null && (
                        <Button
                            asChild
                            variant="link"
                            size="sm"
                            className="h-auto p-0 text-xs text-primary-600"
                        >
                            <Link href={`/orders/${transaction.order_id}`}>
                                عرض الطلب #{transaction.order_id}
                            </Link>
                        </Button>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}

export default function Points({
    balance,
    stats,
    rules,
    transactions,
    pagination,
}: PageProps<PointsPageProps>) {
    const exampleSpend = 1000;
    const examplePoints = Math.round(
        exampleSpend * (Number(rules.base_percent) / 100)
    );
    const hasSpecialRules =
        rules.brands.length > 0 || rules.categories.length > 0;

    return (
        <div dir="rtl" className="pb-6">
            <Head title="نقاطي" />

            <div className="mb-4 flex items-center">
                <Link
                    href="/profile"
                    className="inline-flex items-center gap-1 text-sm font-medium text-primary-600 hover:text-primary-700"
                >
                    <ChevronRight className="h-4 w-4" />
                    <span>العودة إلى إعدادات الحساب</span>
                </Link>
            </div>

            <PageTitle>
                <Star className="h-6 w-6 fill-current" />
                نقاطي
            </PageTitle>

            {/* Balance Hero Card */}
            <Card className="mb-6 overflow-hidden border-0 bg-gradient-to-l from-primary-500 via-primary-600 to-primary-700 text-white shadow-md">
                <CardContent className="space-y-5 p-6">
                    <div className="space-y-1 text-right">
                        <p className="text-sm font-medium text-primary-100">
                            رصيد النقاط الحالي
                        </p>
                        <div className="flex items-baseline gap-2">
                            <span className="text-4xl font-bold tracking-tight">
                                {Math.max(0, balance).toLocaleString("en-US")}
                            </span>
                            <span className="text-base text-primary-100">
                                نقطة
                            </span>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div className="flex items-center gap-2 rounded-xl bg-white/15 px-3 py-2.5 backdrop-blur-sm">
                            <TrendingUp className="h-4 w-4 shrink-0 text-green-200" />
                            <div className="text-right">
                                <p className="text-xs text-primary-100">
                                    إجمالي المكتسب
                                </p>
                                <p className="text-sm font-bold">
                                    +{stats.total_earned.toLocaleString("en-US")}
                                </p>
                            </div>
                        </div>

                        <div className="flex items-center gap-2 rounded-xl bg-white/15 px-3 py-2.5 backdrop-blur-sm">
                            <TrendingDown className="h-4 w-4 shrink-0 text-amber-200" />
                            <div className="text-right">
                                <p className="text-xs text-primary-100">
                                    إجمالي المخصوم
                                </p>
                                <p className="text-sm font-bold">
                                    -{stats.total_deducted.toLocaleString("en-US")}
                                </p>
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>

            <Tabs defaultValue="rules" className="w-full" dir="rtl">
                <TabsList className="mb-4 grid w-full grid-cols-2">
                    <TabsTrigger value="rules">طريقة احتساب النقاط</TabsTrigger>
                    <TabsTrigger value="history">سجل النقاط</TabsTrigger>
                </TabsList>

                <TabsContent value="rules" className="space-y-6">
                    {/* Base Rate Card */}
                    <Card className="border-primary-200 bg-primary-50/60">
                        <CardHeader className="pb-2">
                            <CardTitle className="flex items-center gap-2 text-base text-primary-900">
                                <Sparkles className="h-5 w-5 text-primary-600" />
                                <span>النسبة الأساسية العامة</span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2 text-right">
                            <div className="flex items-baseline gap-2">
                                <span className="text-3xl font-bold text-primary-700">
                                    {formatPercent(rules.base_percent)}%
                                </span>
                                <span className="text-sm text-secondary-600">
                                    من قيمة المنتجات
                                </span>
                            </div>
                            <p className="text-sm text-secondary-700">
                                {Number(rules.base_percent) > 0
                                    ? `مثال: عند شراء منتجات بقيمة ${exampleSpend.toLocaleString("en-US")} ج.م تحصل على ${examplePoints.toLocaleString("en-US")} نقطة.`
                                    : "النسبة الأساسية حالياً 0%. تحقق من العلامات التجارية والفئات ذات النسب الخاصة بالأسفل."}
                            </p>
                        </CardContent>
                    </Card>

                    {/* Brand Rules Grid */}
                    {rules.brands.length > 0 && (
                        <section className="space-y-3">
                            <div className="flex items-center gap-2">
                                <Tag className="h-5 w-5 text-primary-600" />
                                <h3 className="text-lg font-bold text-secondary-900">
                                    نسب خاصة للعلامات التجارية
                                </h3>
                            </div>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {rules.brands.map((rule) => (
                                    <RuleCard
                                        key={`brand-${rule.id}`}
                                        rule={rule}
                                        kind="brand"
                                    />
                                ))}
                            </div>
                        </section>
                    )}

                    {/* Category Rules Grid */}
                    {rules.categories.length > 0 && (
                        <section className="space-y-3">
                            <div className="flex items-center gap-2">
                                <FolderOpen className="h-5 w-5 text-primary-600" />
                                <h3 className="text-lg font-bold text-secondary-900">
                                    نسب خاصة للفئات
                                </h3>
                            </div>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {rules.categories.map((rule) => (
                                    <RuleCard
                                        key={`category-${rule.id}`}
                                        rule={rule}
                                        kind="category"
                                    />
                                ))}
                            </div>
                        </section>
                    )}

                    {!hasSpecialRules && (
                        <Card className="border-dashed">
                            <CardContent className="p-4 text-center text-sm text-muted-foreground">
                                تُطبق النسبة الأساسية العامة على جميع المنتجات حالياً.
                            </CardContent>
                        </Card>
                    )}

                    {/* RTL Priority & Returns Card (replaces LTR Alert) */}
                    <Card className="border-amber-200 bg-amber-50/70">
                        <CardHeader className="pb-2">
                            <CardTitle className="flex items-center gap-2 text-base text-amber-900">
                                <Info className="h-5 w-5 shrink-0 text-amber-600" />
                                <span>ملاحظات مهمة حول الاحتساب والمرتجعات</span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="text-right">
                            <ul className="list-disc space-y-2 pr-5 text-sm leading-relaxed text-amber-950">
                                <li>
                                    أولوية الاحتساب: تُطبق قاعدة{" "}
                                    <strong>العلامة التجارية</strong> أولاً، ثم{" "}
                                    <strong>الفئة المباشرة</strong>، ثم{" "}
                                    <strong>أقرب فئة رئيسية</strong>، وأخيراً{" "}
                                    <strong>النسبة الأساسية العامة</strong>.
                                </li>
                                <li>
                                    تُحتسب النقاط على قيمة المنتجات قبل الخصم وتُضاف
                                    فوراً عند تأكيد الطلب (وقد تكون بعض الفئات أو
                                    العلامات التجارية مستثناة بنسبة 0%).
                                </li>
                                <li>
                                    عند إلغاء أصناف أو عمل مرتجع يتم خصم النقاط
                                    المقابلة لنفس النسبة التي اكتُسبت بها، وتُسترد
                                    تلقائياً عند حذف المرتجع، ولا ينخفض رصيدك عن صفر.
                                </li>
                            </ul>
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="history" className="space-y-3">
                    {transactions.length === 0 ? (
                        <EmptyState
                            icon={History}
                            title="لا توجد حركات نقاط بعد"
                            description="ستظهر هنا جميع عمليات اكتساب وخصم واسترداد النقاط الخاصة بطلباتك."
                        />
                    ) : (
                        <>
                            <div className="space-y-3">
                                {transactions.map((transaction) => (
                                    <TransactionCard
                                        key={transaction.id}
                                        transaction={transaction}
                                    />
                                ))}
                            </div>

                            <PaginationLoadMore
                                dataKey="transactions"
                                paginationKey="pagination"
                                sectionKey="page"
                                currentPage={pagination.current_page}
                                nextPageUrl={pagination.next_page_url}
                                total={pagination.total}
                                LoadingSkeleton={TransactionSkeleton}
                            />
                        </>
                    )}
                </TabsContent>
            </Tabs>
        </div>
    );
}
