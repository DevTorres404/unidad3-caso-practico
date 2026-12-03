import { useId } from "react";

interface BrandLogoProps {
  size?: number;
  className?: string;
}

export function BrandLogo({ size = 32, className }: BrandLogoProps) {
  const gradId = useId();
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 40 40"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      className={className}
      aria-hidden="true"
    >
      <defs>
        <linearGradient
          id={gradId}
          x1="4"
          y1="2"
          x2="36"
          y2="38"
          gradientUnits="userSpaceOnUse"
        >
          <stop offset="0%" stopColor="#0A56EA" />
          <stop offset="100%" stopColor="#1646A6" />
        </linearGradient>
      </defs>
      <rect width="40" height="40" rx="11" fill={`url(#${gradId})`} />
      <rect x="11.5" y="9.5" width="17" height="11.5" rx="4.2" fill="#FFFFFF" />
      <rect
        x="7.2"
        y="17"
        width="4"
        height="10.8"
        rx="2"
        fill="#EDF2FF"
        fillOpacity="0.95"
      />
      <rect
        x="28.8"
        y="17"
        width="4"
        height="10.8"
        rx="2"
        fill="#EDF2FF"
        fillOpacity="0.95"
      />
      <rect x="11.5" y="23" width="17" height="4.8" rx="2.4" fill="#FFFFFF" />
      <path
        d="M15 30.8H25"
        stroke="#EDF2FF"
        strokeWidth="2.3"
        strokeLinecap="round"
        strokeOpacity="0.9"
      />
      <circle
        cx="29.5"
        cy="10.5"
        r="4"
        fill="#F42D53"
        stroke="#0A56EA"
        strokeWidth="1.6"
      />
    </svg>
  );
}
