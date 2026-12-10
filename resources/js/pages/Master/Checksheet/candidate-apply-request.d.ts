export interface CandidateApplyFormData {
    checksheet_code: string;
    checksheet_name: string;
    description: string | null;
    is_active: string;
}

export interface CandidateApplyRequest {
    checksheet_code: string;
    checksheet_name: string;
    description: string | null;
    is_active: string;
    wizard_payload: string;
    token: string;
    confirmed: 1;
}

export declare function buildCandidateApplyRequest(
    form: CandidateApplyFormData,
    wizardPayload: string,
    token: string,
): CandidateApplyRequest;

export declare function normalizeCandidateStandards(input: unknown): Record<string, Record<string, unknown>[]>;

export declare function serializeCandidateStandards(input: Record<string, unknown[]>): Record<string, Record<string, unknown>[]>;

export declare function duplicateCandidateStandard(
    source: Record<string, unknown>,
    standards: unknown[],
): Record<string, unknown>;

export declare function presetMembersForDraft(
    preset: { actions?: { id: unknown; semantic_code?: unknown }[] } | null,
    catalog: unknown[],
): { id: number; semantic_code: 'ok' | 'ng' | null }[];

export declare function createCandidateStandardDraftKey(id?: unknown): string;

export declare function withCandidateStandardDraftKeys(
    standards: Record<string, unknown[]>,
): Record<string, (Record<string, unknown> & { draftKey: string })[]>;

export declare function duplicateCandidatePart(
    part: { id?: unknown; name?: string; description?: string },
    standards: unknown[],
    existingParts: { name?: string }[],
    partId: string,
): { part: { id: string; name: string; description: string }; standards: Record<string, unknown>[] };

export interface StandardActionCondition {
    label: string;
    assessment: string | null;
}

export interface StandardActionGroups {
    condition: string[];
    conditionEntries: StandardActionCondition[];
    maintenance: string[];
}

export declare function groupStandardActions(
    standard: Record<string, unknown>,
    catalog: unknown[],
): StandardActionGroups;

export declare function candidateStandardSummary(
    standard: Record<string, unknown>,
    catalog: unknown[],
): string;
export declare function candidateRangeGuidance(standard: Record<string, unknown>): string;
export declare function candidateErrorStep(errors: Record<string, unknown>): number;
export declare function candidateMachineError(errors?: Record<string, unknown> | null): string;

export interface Step6ActionState {
    isCreate?: boolean;
    scheduleChanged?: boolean;
    newMachineSelected?: boolean;
    previewStatus?: string | null;
    previewToken?: string | null;
    previewMatchesSchedule?: boolean;
    processing?: boolean;
}

export interface Step6Action {
    label: string;
    mode: 'post' | 'put' | 'apply';
    disabled: boolean;
    reloadVisible: boolean;
    reason: string;
}

export declare function resolveStep6Action(state?: Step6ActionState): Step6Action;

export interface ScheduleReviewConfiguration {
    frequency: string;
    routine: string;
    machines: string;
    status: string;
}

export interface ScheduleReviewSummary {
    unchanged: boolean;
    blocking: string;
    configuration: ScheduleReviewConfiguration;
    cancellations: string;
    reassurance: string;
}

export interface ScheduleReviewState {
    isCreate?: boolean;
    scheduleChanged?: boolean;
    newMachineSelected?: boolean;
    originalSchedule?: Record<string, unknown>;
    schedule?: Record<string, unknown>;
    machineCount?: number;
    newMachineCount?: number;
    persistedActive?: boolean;
    targetActive?: boolean;
    preview?: Record<string, unknown> | null;
    previewMatchesSchedule?: boolean;
    previewBusy?: boolean;
    previewError?: string;
}

export declare function buildScheduleReviewSummary(state?: ScheduleReviewState): ScheduleReviewSummary;
