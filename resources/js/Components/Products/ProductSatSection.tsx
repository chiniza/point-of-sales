import { IconReceiptTax } from "@tabler/icons-react";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import { useTranslation } from "react-i18next";

// Claves comunes del catálogo SAT c_ClaveUnidad.
const SAT_UNITS = [
    "H87", "E48", "ACT", "XUN", "KT", "SET", "XBX", "XPK", "PR", "DZN",
    "KGM", "GRM", "LTR", "MLT", "MTR", "MTK", "MTQ", "CMT", "HUR", "DAY", "MON",
];

const OBJETOS_IMP = ["01", "02", "03", "04"];

export default function ProductSatSection({ data, setData, errors }) {
    const { t } = useTranslation();
    const units = SAT_UNITS.includes(data.sat_clave_unidad)
        ? SAT_UNITS
        : [data.sat_clave_unidad, ...SAT_UNITS].filter(Boolean);
    const selectClass =
        "w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 py-2 text-sm";

    return (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
            <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-1 flex items-center gap-2">
                <IconReceiptTax size={18} />{t("products.satTitle")}
            </h3>
            <p className="text-xs text-slate-500 dark:text-slate-400 mb-4">{t("products.satHint")}</p>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                <Field label={t("products.satClaveProdServ")} error={errors.sat_clave_prod_serv}>
                    <Input
                        type="text"
                        inputMode="numeric"
                        maxLength={8}
                        required
                        pattern="[0-9]{8}"
                        value={data.sat_clave_prod_serv}
                        onChange={(e) => setData("sat_clave_prod_serv", e.target.value.replace(/\D/g, ""))}
                        placeholder="01010101"
                    />
                </Field>
                <Field label={t("products.satClaveUnidad")} error={errors.sat_clave_unidad}>
                    <select
                        className={selectClass}
                        value={data.sat_clave_unidad}
                        onChange={(e) => setData("sat_clave_unidad", e.target.value)}
                    >
                        {units.map((unit) => (
                            <option key={unit} value={unit}>
                                {unit} — {t(`products.satUnits.${unit}`, { defaultValue: unit })}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label={t("products.satObjetoImp")} error={errors.sat_objeto_imp}>
                    <select
                        className={selectClass}
                        value={data.sat_objeto_imp}
                        onChange={(e) => setData("sat_objeto_imp", e.target.value)}
                    >
                        {OBJETOS_IMP.map((objeto) => (
                            <option key={objeto} value={objeto}>
                                {objeto} — {t(`products.satObjetoImpOptions.${objeto}`)}
                            </option>
                        ))}
                    </select>
                </Field>
            </div>
            {data.sat_clave_prod_serv === "01010101" && (
                <p className="text-xs text-amber-600 dark:text-amber-400 mt-3">{t("products.satGenericWarning")}</p>
            )}
        </div>
    );
}
