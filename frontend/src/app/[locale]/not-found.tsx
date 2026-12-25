import { useTranslations } from "next-intl";
import { ButtonLink, Card, PageTitle } from "@/components/ui";

export default function NotFound() {
  const t = useTranslations("NotFound");
  return (
    <Card className="mx-auto mt-8 max-w-md text-center">
      <PageTitle>{t("title")}</PageTitle>
      <ButtonLink href="/">{t("back")}</ButtonLink>
    </Card>
  );
}
