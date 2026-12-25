"use client";

import QRCode from "qrcode";
import { useEffect, useState } from "react";

/** QR code (SVG) qui encode le numéro d'inventaire de l'équipement (RG-40). */
export function QrCode({ value, label, size = 160 }: { value: string; label: string; size?: number }) {
  const [svg, setSvg] = useState<string | null>(null);
  useEffect(() => {
    let alive = true;
    QRCode.toString(value, { type: "svg", errorCorrectionLevel: "M", margin: 1 })
      .then((s) => alive && setSvg(s))
      .catch(() => alive && setSvg(null));
    return () => {
      alive = false;
    };
  }, [value]);
  if (!svg) return null;
  return (
    // eslint-disable-next-line @next/next/no-img-element -- SVG généré localement, sans optimisation d'image
    <img
      className="rounded-sm bg-white"
      width={size}
      height={size}
      alt={label}
      src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`}
    />
  );
}
