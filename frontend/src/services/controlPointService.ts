import { apiRequest } from './apiClient';
import type { ApiResponse } from '../types/auth';
import type { ControlPointExam } from '../types/controlPoint';

export const controlPointService = {
  async getExamsForReports(signal?: AbortSignal): Promise<ControlPointExam[]> {
    const response = await apiRequest<ApiResponse<ControlPointExam[]>>(
      '/exam-reports/assigned-exams',
      { signal },
    );

    return response.data;
  },
};
