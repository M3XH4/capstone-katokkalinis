import { MaterialCommunityIcons } from "@expo/vector-icons";
import React, { useMemo, useState } from "react";
import {
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";

export interface LocationOption {
  label: string;
  subtitle?: string;
  tag?: string;
  barangayId?: number;
  district?: "District 1" | "District 2" | "Poblacion" | "Market";
}

export const CDO_DISTRICTS_AND_LOCATIONS: LocationOption[] = [
  { label: "Cogon Public Market", subtitle: "Commercial Market Zone", district: "Market" },
  { label: "Carmen Public Market", subtitle: "Commercial Market Zone", district: "Market" },
];

export const PILOT_BARANGAYS_1_TO_40: LocationOption[] = Array.from({ length: 40 }, (_, i) => ({
  label: `Barangay ${i + 1}`,
  subtitle: "CDO Poblacion Pilot Barangay",
  barangayId: i + 1,
  district: "Poblacion",
}));

interface LocationDropdownPickerProps {
  value: string;
  onChange: (value: string, barangayId?: number) => void;
  placeholder?: string;
  currentLocation?: string | null;
  extraOptions?: LocationOption[];
  barangays?: { id: number; name: string }[];
  accentColor?: string;
  allowCustomInput?: boolean;
}

/**
 * Combined Search Bar + Dropdown Button (Combobox) for Barangays, Districts,
 * Route Stops, and Current Updated Location. Works smoothly inside Modals.
 */
export default function LocationDropdownPicker({
  value,
  onChange,
  placeholder = "Search or select barangay / location...",
  currentLocation,
  extraOptions = [],
  barangays,
  accentColor = "#15803D",
  allowCustomInput = true,
}: LocationDropdownPickerProps) {
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");

  const allOptions = useMemo<LocationOption[]>(() => {
    const seen = new Set<string>();
    const list: LocationOption[] = [];

    const pushUnique = (opt: LocationOption) => {
      const key = opt.label.trim().toLowerCase();
      if (!key || seen.has(key)) return;
      seen.add(key);
      list.push(opt);
    };

    const trimmedCurrent = String(currentLocation || "").trim();
    if (trimmedCurrent) {
      pushUnique({
        label: trimmedCurrent,
        subtitle: "Driver's live current updated location",
        tag: "CURRENT",
      });
    }

    for (const extra of extraOptions) {
      pushUnique(extra);
    }

    for (const loc of CDO_DISTRICTS_AND_LOCATIONS) {
      pushUnique(loc);
    }

    const brgySource: LocationOption[] =
      Array.isArray(barangays) && barangays.length > 0
        ? barangays.map((b) => ({
            label: b.name,
            subtitle: "CDO Pilot Barangay",
            barangayId: b.id,
            district: "Poblacion",
          }))
        : PILOT_BARANGAYS_1_TO_40;

    for (const b of brgySource) {
      pushUnique(b);
    }

    return list;
  }, [currentLocation, extraOptions, barangays]);

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return allOptions;
    return allOptions.filter(
      (opt) =>
        opt.label.toLowerCase().includes(q) ||
        (opt.subtitle && opt.subtitle.toLowerCase().includes(q)) ||
        (opt.tag && opt.tag.toLowerCase().includes(q)) ||
        (opt.barangayId && String(opt.barangayId) === q)
    );
  }, [allOptions, query]);

  const displayInputText = open ? query : value;

  const handleSelectOption = (opt: LocationOption) => {
    onChange(opt.label, opt.barangayId);
    setQuery("");
    setOpen(false);
  };

  const handleTextChange = (text: string) => {
    if (!open) setOpen(true);
    setQuery(text);
    if (allowCustomInput) {
      const exactMatch = allOptions.find(
        (o) => o.label.toLowerCase() === text.trim().toLowerCase()
      );
      onChange(text, exactMatch?.barangayId);
    }
  };

  const handleToggleDropdown = () => {
    if (open) {
      setOpen(false);
      setQuery("");
    } else {
      setQuery("");
      setOpen(true);
    }
  };

  const trimmedQuery = query.trim();
  const hasExactMatch =
    trimmedQuery.length > 0 &&
    allOptions.some((o) => o.label.toLowerCase() === trimmedQuery.toLowerCase());

  return (
    <View style={styles.container}>
      <View
        style={[
          styles.inputRow,
          open && { borderColor: accentColor, backgroundColor: "#FFFFFF" },
        ]}
      >
        <MaterialCommunityIcons
          name={open ? "magnify" : "map-marker-outline"}
          size={18}
          color={value || open ? accentColor : "#7A8D78"}
        />
        <TextInput
          style={styles.input}
          value={displayInputText}
          onFocus={() => {
            setQuery(value || "");
            setOpen(true);
          }}
          onChangeText={handleTextChange}
          placeholder={placeholder}
          placeholderTextColor="#9AA998"
          autoCorrect={false}
        />
        {open && query.length > 0 ? (
          <TouchableOpacity
            onPress={() => {
              setQuery("");
              if (allowCustomInput) onChange("", undefined);
            }}
            hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}
            style={styles.iconBtn}
          >
            <MaterialCommunityIcons name="close-circle" size={16} color="#94A3B8" />
          </TouchableOpacity>
        ) : null}
        <TouchableOpacity
          onPress={handleToggleDropdown}
          style={[styles.dropdownBtn, open && { backgroundColor: "#F1F5F9" }]}
          activeOpacity={0.75}
          hitSlop={{ top: 6, bottom: 6, left: 6, right: 6 }}
        >
          <MaterialCommunityIcons
            name={open ? "chevron-up" : "chevron-down"}
            size={20}
            color={accentColor}
          />
        </TouchableOpacity>
      </View>

      {open ? (
        <View style={styles.dropdownBox}>
          <ScrollView
            nestedScrollEnabled
            keyboardShouldPersistTaps="handled"
            showsVerticalScrollIndicator={true}
            style={styles.dropdownScroll}
          >
            {allowCustomInput && trimmedQuery.length >= 2 && !hasExactMatch ? (
              <TouchableOpacity
                style={[styles.optionRow, styles.customOptionRow]}
                activeOpacity={0.75}
                onPress={() => {
                  onChange(trimmedQuery, undefined);
                  setQuery("");
                  setOpen(false);
                }}
              >
                <MaterialCommunityIcons name="plus-circle" size={16} color={accentColor} />
                <View style={{ flex: 1 }}>
                  <Text style={[styles.optionLabel, { color: accentColor }]}>
                    Use &quot;{trimmedQuery}&quot;
                  </Text>
                  <Text style={styles.optionSub}>Custom location / street input</Text>
                </View>
              </TouchableOpacity>
            ) : null}

            {filtered.length === 0 ? (
              <View style={styles.emptyRow}>
                <Text style={styles.emptyText}>No matching barangay or location found.</Text>
              </View>
            ) : (
              filtered.map((opt) => {
                const isSelected = value.trim().toLowerCase() === opt.label.toLowerCase();
                return (
                  <TouchableOpacity
                    key={`${opt.tag || "loc"}-${opt.label}`}
                    style={[
                      styles.optionRow,
                      isSelected && { backgroundColor: "#F0FDF4" },
                    ]}
                    activeOpacity={0.75}
                    onPress={() => handleSelectOption(opt)}
                  >
                    <MaterialCommunityIcons
                      name={
                        opt.tag === "CURRENT"
                          ? "crosshairs-gps"
                          : opt.tag === "ROUTE STOP"
                          ? "map-marker-path"
                          : "map-marker"
                      }
                      size={16}
                      color={
                        opt.tag === "CURRENT" || isSelected ? accentColor : "#64748B"
                      }
                    />
                    <View style={{ flex: 1 }}>
                      <View style={styles.optionTopLine}>
                        <Text
                          style={[
                            styles.optionLabel,
                            isSelected && { color: accentColor, fontWeight: "800" },
                          ]}
                          numberOfLines={1}
                        >
                          {opt.label}
                        </Text>
                        {opt.tag ? (
                          <View
                            style={[
                              styles.tagPill,
                              opt.tag === "CURRENT" && {
                                backgroundColor: "#DCFCE7",
                                borderColor: "#86EFAC",
                              },
                            ]}
                          >
                            <Text
                              style={[
                                styles.tagPillText,
                                opt.tag === "CURRENT" && { color: "#15803D" },
                              ]}
                            >
                              {opt.tag}
                            </Text>
                          </View>
                        ) : null}
                      </View>
                      {opt.subtitle ? (
                        <Text style={styles.optionSub} numberOfLines={1}>
                          {opt.subtitle}
                        </Text>
                      ) : null}
                    </View>
                    {isSelected ? (
                      <MaterialCommunityIcons
                        name="check-circle"
                        size={17}
                        color={accentColor}
                      />
                    ) : null}
                  </TouchableOpacity>
                );
              })
            )}
          </ScrollView>
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    width: "100%",
    marginBottom: 4,
  },
  inputRow: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#F7FAF6",
    borderRadius: 10,
    borderWidth: 1.2,
    borderColor: "#D8E6D7",
    paddingLeft: 11,
    paddingRight: 5,
    height: 44,
  },
  input: {
    flex: 1,
    marginLeft: 8,
    fontSize: 13,
    fontWeight: "600",
    color: "#1E331B",
    paddingVertical: 6,
  },
  iconBtn: {
    paddingHorizontal: 5,
  },
  dropdownBtn: {
    width: 32,
    height: 32,
    borderRadius: 8,
    alignItems: "center",
    justifyContent: "center",
  },
  dropdownBox: {
    marginTop: 5,
    backgroundColor: "#FFFFFF",
    borderRadius: 10,
    borderWidth: 1,
    borderColor: "#D8E6D7",
    maxHeight: 195,
    overflow: "hidden",
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 3 },
    shadowOpacity: 0.08,
    shadowRadius: 8,
    elevation: 3,
  },
  dropdownScroll: {
    maxHeight: 195,
  },
  optionRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 9,
    paddingHorizontal: 11,
    paddingVertical: 9,
    borderBottomWidth: 1,
    borderBottomColor: "#F1F5F9",
  },
  customOptionRow: {
    backgroundColor: "#F8FAFC",
  },
  optionTopLine: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
  },
  optionLabel: {
    fontSize: 12.5,
    fontWeight: "700",
    color: "#1E293B",
    flexShrink: 1,
  },
  optionSub: {
    fontSize: 10.5,
    color: "#64748B",
    marginTop: 1,
  },
  tagPill: {
    backgroundColor: "#EFF6FF",
    borderWidth: 1,
    borderColor: "#BFDBFE",
    paddingHorizontal: 6,
    paddingVertical: 1,
    borderRadius: 999,
  },
  tagPillText: {
    fontSize: 8.5,
    fontWeight: "800",
    color: "#1D4ED8",
  },
  emptyRow: {
    paddingVertical: 14,
    paddingHorizontal: 12,
    alignItems: "center",
  },
  emptyText: {
    fontSize: 12,
    color: "#64748B",
  },
});
