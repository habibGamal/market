import { Card, CardContent } from "@/Components/ui/card";
import { Phone, Mail, MapPin, MessageCircle, ExternalLink } from "lucide-react";
import { usePage } from "@inertiajs/react";
import { PageProps } from "@/types";

interface SupportSettings {
    phone: string;
    hours: string;
    email: string;
    address: string;
    chatHours: string;
}

interface SupportContactProps extends PageProps {
    supportSettings: SupportSettings;
}

/**
 * Normalize an Egyptian/international phone string into a wa.me URL.
 */
function formatWhatsAppUrl(phone: string): string | null {
    let digits = phone.replace(/[^0-9]/g, "");
    if (!digits) {
        return null;
    }
    if (digits.startsWith("00")) {
        digits = digits.slice(2);
    } else if (digits.startsWith("01")) {
        digits = `2${digits}`;
    }
    return `https://wa.me/${digits}`;
}

export function SupportContact() {
    const { supportSettings } = usePage<SupportContactProps>().props;
    const whatsappUrl = formatWhatsAppUrl(supportSettings.phone || "");

    return (
        <div className="grid md:grid-cols-1 gap-6">
            <Card className="shadow-sm" dir="rtl">
                <CardContent className="p-6">
                    <h3 className="text-xl font-bold mb-4 text-primary-700">
                        معلومات الاتصال
                    </h3>

                    <div className="space-y-4">
                        {whatsappUrl ? (
                            <a
                                href={whatsappUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="flex items-start space-x-4 space-x-reverse rounded-lg p-2 -m-2 transition-colors hover:bg-green-50 group"
                            >
                                <div className="bg-green-100 p-2 rounded-full transition-colors group-hover:bg-green-200">
                                    <MessageCircle className="h-5 w-5 text-green-600" />
                                </div>
                                <div className="flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <p className="font-medium text-secondary-900 group-hover:text-green-700 transition-colors">
                                            اتصل بنا
                                        </p>
                                        <span className="inline-flex items-center gap-1 rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700">
                                            تواصل عبر واتساب
                                            <ExternalLink className="h-3 w-3" />
                                        </span>
                                    </div>
                                    <p
                                        dir="ltr"
                                        className="text-sm text-green-700 font-medium text-right group-hover:underline"
                                    >
                                        {supportSettings.phone}
                                    </p>
                                    <p className="text-sm text-secondary-600">
                                        {supportSettings.hours}
                                    </p>
                                </div>
                            </a>
                        ) : (
                            <div className="flex items-start space-x-4 space-x-reverse">
                                <div className="bg-primary-100 p-2 rounded-full">
                                    <Phone className="h-5 w-5 text-primary-600" />
                                </div>
                                <div className="flex-1">
                                    <p className="font-medium">اتصل بنا</p>
                                    <p className="text-sm text-secondary-600">
                                        {supportSettings.phone}
                                    </p>
                                    <p className="text-sm text-secondary-600">
                                        {supportSettings.hours}
                                    </p>
                                </div>
                            </div>
                        )}

                        <div className="flex items-start space-x-4 space-x-reverse">
                            <div className="bg-primary-100 p-2 rounded-full">
                                <Mail className="h-5 w-5 text-primary-600" />
                            </div>
                            <div className="flex-1">
                                <p className="font-medium">البريد الإلكتروني</p>
                                <p className="text-sm text-secondary-600">
                                    {supportSettings.email}
                                </p>
                                <p className="text-sm text-secondary-600">
                                    الرد خلال 24 ساعة
                                </p>
                            </div>
                        </div>

                        <div className="flex items-start space-x-4 space-x-reverse">
                            <div className="bg-primary-100 p-2 rounded-full">
                                <MapPin className="h-5 w-5 text-primary-600" />
                            </div>
                            <div className="flex-1">
                                <p className="font-medium">العنوان</p>
                                <p className="text-sm text-secondary-600">
                                    {supportSettings.address}
                                </p>
                            </div>
                        </div>

                        <div className="flex items-start space-x-4 space-x-reverse">
                            <div className="bg-primary-100 p-2 rounded-full">
                                <MessageCircle className="h-5 w-5 text-primary-600" />
                            </div>
                            <div className="flex-1">
                                <p className="font-medium">الدردشة المباشرة</p>
                                <p className="text-sm text-secondary-600">
                                    {supportSettings.chatHours}
                                </p>
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
