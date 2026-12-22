import SalesReturnForm from "./Form";
import { useAuthorization } from "@/Utils/authorization";
import { IconPrinter } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

export default function Show({ salesReturn, transaction }) {
    const { can } = useAuthorization();
    const { t } = useTranslation();

    return (
        <>
            <div className="mb-4 flex justify-end">
                <a
                    href={`${route("sales-returns.ticket", salesReturn.id)}?print=1`}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300"
                >
                    <IconPrinter size={18} />
                    {t("receipt.thermal")}
                </a>
            </div>
            <SalesReturnForm
            title={salesReturn.code}
            transaction={transaction}
            salesReturn={salesReturn}
            submitRoute={route("sales-returns.update", salesReturn.id)}
            submitMethod="patch"
            canEdit={
                salesReturn.status === "draft" &&
                can("sales-returns-create")
            }
            canComplete={
                salesReturn.status === "draft" &&
                can("sales-returns-complete")
            }
                completeRoute={route("sales-returns.complete", salesReturn.id)}
            />
        </>
    );
}

Show.layout = SalesReturnForm.layout;
