import React from "react";
import { View } from "react-native";
import Svg, { Circle, Path, Rect } from "react-native-svg";

export type VehicleCategory = "pickup" | "garbage_truck" | "tricycle";

export function detectVehicleCategory(truckType?: string | null): VehicleCategory {
  const lower = String(truckType || "").toLowerCase();
  if (
    lower.includes("tricycle") ||
    lower.includes("trike") ||
    lower.includes("bao") ||
    lower.includes("rickshaw") ||
    lower.includes("pedicab")
  ) {
    return "tricycle";
  }
  if (lower.includes("pickup") || lower.includes("pick-up")) {
    return "pickup";
  }
  return "garbage_truck";
}

interface VehicleIllustrationProps {
  truckType?: string | null;
  category?: VehicleCategory;
  width?: number;
  height?: number;
}

export default function VehicleIllustration({
  truckType,
  category,
  width = 64,
  height = 42,
}: VehicleIllustrationProps) {
  const resolved = category || detectVehicleCategory(truckType);

  if (resolved === "pickup") {
    return (
      <View style={{ width, height, alignItems: "center", justifyContent: "center" }}>
        <Svg width={width} height={height} viewBox="0 0 80 50" fill="none">
          {/* Bed */}
          <Rect x="6" y="20" width="34" height="16" rx="3" fill="#E2E8F0" stroke="#475569" strokeWidth="2" />
          {/* Cabin */}
          <Path
            d="M40 12H55L63 22H72C74 22 75 23.5 75 25.5V36H40V12Z"
            fill="#F8FAFC"
            stroke="#475569"
            strokeWidth="2"
          />
          {/* Window */}
          <Path d="M44 15H53.5L59 22H44V15Z" fill="#BAE6FD" stroke="#475569" strokeWidth="1.5" />
          {/* Wheels */}
          <Circle cx="22" cy="37" r="7" fill="#1E293B" />
          <Circle cx="22" cy="37" r="3" fill="#CBD5E1" />
          <Circle cx="60" cy="37" r="7" fill="#1E293B" />
          <Circle cx="60" cy="37" r="3" fill="#CBD5E1" />
        </Svg>
      </View>
    );
  }

  if (resolved === "tricycle") {
    return (
      <View style={{ width, height, alignItems: "center", justifyContent: "center" }}>
        <Svg width={width} height={height} viewBox="0 0 80 50" fill="none">
          {/* Rear cargo box */}
          <Rect x="10" y="13" width="32" height="22" rx="3" fill="#FACC15" stroke="#854D0E" strokeWidth="2" />
          <Rect x="14" y="17" width="24" height="9" rx="2" fill="#FEF08A" />
          {/* Front canopy & windshield */}
          <Path
            d="M42 12H56C61 12 65 16 66 22L68 35H42V12Z"
            fill="#2E7D32"
            stroke="#14532D"
            strokeWidth="2"
          />
          <Path d="M46 15H55C58 15 61 18 61.5 22H46V15Z" fill="#E0F2FE" />
          {/* Headlight */}
          <Circle cx="66" cy="28" r="2.5" fill="#FEF08A" />
          {/* Wheels */}
          <Circle cx="24" cy="38" r="6.5" fill="#1E293B" />
          <Circle cx="24" cy="38" r="2.5" fill="#CBD5E1" />
          <Circle cx="58" cy="38" r="6.5" fill="#1E293B" />
          <Circle cx="58" cy="38" r="2.5" fill="#CBD5E1" />
        </Svg>
      </View>
    );
  }

  // Default: Garbage / Compactor Truck (Green & White matching reference)
  return (
    <View style={{ width, height, alignItems: "center", justifyContent: "center" }}>
      <Svg width={width} height={height} viewBox="0 0 80 50" fill="none">
        {/* Compactor hopper & body */}
        <Path
          d="M6 15C6 12.8 7.8 11 10 11H46V35H6V15Z"
          fill="#2E7D32"
          stroke="#14532D"
          strokeWidth="2"
        />
        <Rect x="11" y="15" width="30" height="14" rx="2" fill="#4ADE80" opacity="0.45" />
        {/* Cab */}
        <Path
          d="M46 16H63L72 24V35H46V16Z"
          fill="#FFFFFF"
          stroke="#14532D"
          strokeWidth="2"
        />
        {/* Windshield */}
        <Path d="M50 19H61.5L67 24H50V19Z" fill="#BAE6FD" stroke="#14532D" strokeWidth="1.5" />
        {/* Bumper */}
        <Rect x="4" y="34" width="70" height="3" rx="1.5" fill="#334155" />
        {/* Wheels */}
        <Circle cx="20" cy="38" r="7" fill="#1E293B" />
        <Circle cx="20" cy="38" r="3" fill="#CBD5E1" />
        <Circle cx="60" cy="38" r="7" fill="#1E293B" />
        <Circle cx="60" cy="38" r="3" fill="#CBD5E1" />
      </Svg>
    </View>
  );
}
