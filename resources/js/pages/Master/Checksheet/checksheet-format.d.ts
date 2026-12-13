export interface SchedulePatternInput {
    frequency_type?: string;
    weekly_days?: number[];
    monthly_day?: number | null;
}

export declare const weekdayLabels: { id: number; label: string }[];

export declare function frequencyLabel(value: string | null | undefined): string;

export declare function localDateFromInput(value: unknown): Date | null;

export declare function dateOnlyFromInput(value: unknown): string;

export declare function formatDateOnly(value: unknown): string;

export declare function formatSchedulePattern(schedule?: SchedulePatternInput): string;
