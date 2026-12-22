import { IconList } from "@tabler/icons-react";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import { useTranslation } from "react-i18next";
import type { ProductFormData } from "./ProductForm";

export type PriceListOption = { id: number; name: string; slug?: string };

type Props = {
    data: ProductFormData;
    setData: (key: string, value: unknown) => void;
    errors: Record<string, string>;
    priceLists?: PriceListOption[];
    primaryPriceListId?: number;
};

export default function ProductPriceListsSection({ data, setData, errors, priceLists = [], primaryPriceListId }: Props) {
    const { t } = useTranslation();
    if (!priceLists.length) return null;
    return (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
            <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-1 flex items-center gap-2">
                <IconList size={18} />
                {t("products.priceListsTitle")}
            </h3>
            <p className="text-xs text-slate-500 dark:text-slate-400 mb-4">{t("products.priceListsHint")}</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                {priceLists.map((list) => (
                    <Field
                        key={list.id}
                        label={t("products.priceListPrice", { name: list.name })}
                        error={
                            errors[`price_list_prices.${list.id}`] ??
                            (list.id === primaryPriceListId ? errors.sell_price : undefined)
                        }
                    >
                        <Input
                            type="number"
                            min="0"
                            value={data.price_list_prices?.[list.id] ?? ""}
                            onChange={(e) => {
                                setData("price_list_prices", {
                                    ...data.price_list_prices,
                                    [list.id]: e.target.value,
                                });
                                // Menudeo es el precio principal: sell_price lo sigue.
                                if (list.id === primaryPriceListId) {
                                    setData("sell_price", e.target.value);
                                }
                            }}
                            placeholder={
                                list.id === primaryPriceListId
                                    ? "0"
                                    : String(
                                          (primaryPriceListId != null &&
                                              data.price_list_prices?.[primaryPriceListId]) ||
                                              data.sell_price ||
                                              "0"
                                      )
                            }
                        />
                    </Field>
                ))}
            </div>
        </div>
    );
}
