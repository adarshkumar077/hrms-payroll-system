import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_error.dart';
import '../../auth/data/auth_controller.dart';

typedef Json = Map<String, dynamic>;

const kEmploymentStatuses = [
  'ACTIVE',
  'PROBATION',
  'NOTICE',
  'INACTIVE',
  'TERMINATED',
  'RESIGNED',
];

class EmployeeRow {
  EmployeeRow(this.json);
  final Json json;

  String get id => json['id'] as String;
  String get code => (json['employeeCode'] ?? '') as String;
  String get firstName => (json['firstName'] ?? '') as String;
  String get lastName => (json['lastName'] ?? '') as String;
  String get fullName => '$firstName $lastName'.trim();
  String? get email => json['email'] as String?;
  String? get mobile => json['mobile'] as String?;
  String? get department => json['department'] as String?;
  String? get designation => json['designation'] as String?;
  String get status => (json['status'] ?? '') as String;
  bool get isActive => json['isActive'] != false;
}

class EmployeePage {
  const EmployeePage({
    required this.total,
    required this.page,
    required this.pageSize,
    required this.items,
  });
  final int total;
  final int page;
  final int pageSize;
  final List<EmployeeRow> items;

  int get pageCount => total == 0 ? 1 : (total / pageSize).ceil();

  factory EmployeePage.fromJson(Json j) => EmployeePage(
        total: (j['total'] as num?)?.toInt() ?? 0,
        page: (j['page'] as num?)?.toInt() ?? 1,
        pageSize: (j['pageSize'] as num?)?.toInt() ?? 20,
        items: ((j['items'] as List?) ?? const [])
            .map((e) => EmployeeRow((e as Map).cast<String, dynamic>()))
            .toList(),
      );
}

class EmployeeQuery {
  const EmployeeQuery({
    this.search = '',
    this.department = '',
    this.status,
    this.showInactive = false,
    this.page = 1,
    this.pageSize = 20,
  });
  final String search;
  final String department;
  final String? status;
  final bool showInactive;
  final int page;
  final int pageSize;

  EmployeeQuery copyWith({
    String? search,
    String? department,
    Object? status = _keep,
    bool? showInactive,
    int? page,
  }) =>
      EmployeeQuery(
        search: search ?? this.search,
        department: department ?? this.department,
        status: identical(status, _keep) ? this.status : status as String?,
        showInactive: showInactive ?? this.showInactive,
        page: page ?? this.page,
        pageSize: pageSize,
      );

  static const _keep = Object();

  @override
  bool operator ==(Object other) =>
      other is EmployeeQuery &&
      other.search == search &&
      other.department == department &&
      other.status == status &&
      other.showInactive == showInactive &&
      other.page == page &&
      other.pageSize == pageSize;

  @override
  int get hashCode =>
      Object.hash(search, department, status, showInactive, page, pageSize);
}

class ImportRowError {
  ImportRowError(this.field, this.message);
  final String field;
  final String message;
}

class ImportPreviewRow {
  ImportPreviewRow(this.json);
  final Json json;
  int get row => (json['row'] as num?)?.toInt() ?? 0;
  String get employeeCode => (json['employeeCode'] ?? '') as String;
  String get name => (json['name'] ?? '') as String;
  String get status => (json['status'] ?? '') as String;
  List<ImportRowError> get errors => ((json['errors'] as List?) ?? const [])
      .map((e) => ImportRowError(
          '${(e as Map)['field'] ?? ''}', '${e['message'] ?? ''}'))
      .toList();
}

class ImportPreview {
  ImportPreview(this.json);
  final Json json;
  String get jobId => json['jobId'] as String;
  Json get summary => ((json['summary'] as Map?) ?? {}).cast<String, dynamic>();
  int get ready => (summary['ready'] as num?)?.toInt() ?? 0;
  int get errors => (summary['errors'] as num?)?.toInt() ?? 0;
  int get existing => (summary['existing'] as num?)?.toInt() ?? 0;
  int get totalRows => (summary['totalRows'] as num?)?.toInt() ?? 0;
  bool get canImport => json['canImport'] == true;
  List<String> get unknownColumns =>
      ((json['unknownColumns'] as List?) ?? const []).map((e) => '$e').toList();
  List<ImportPreviewRow> get rows => ((json['rows'] as List?) ?? const [])
      .map((e) => ImportPreviewRow((e as Map).cast<String, dynamic>()))
      .toList();
}

class EmployeesRepository {
  EmployeesRepository(this.api);
  final ApiClient api;

  Future<EmployeePage> list(EmployeeQuery q) async {
    final res = await api.get<Json>('/employees', query: {
      if (q.search.trim().isNotEmpty) 'search': q.search.trim(),
      if (q.department.trim().isNotEmpty) 'department': q.department.trim(),
      if (q.status != null) 'status': q.status,
      if (!q.showInactive) 'isActive': 'true',
      'page': '${q.page}',
      'pageSize': '${q.pageSize}',
    });
    return EmployeePage.fromJson(res);
  }

  Future<Json> get(String id) => api.get<Json>('/employees/$id');

  Future<String> nextCode() async =>
      (await api.get<Json>('/employees/next-code'))['employeeCode'] as String;

  Future<bool> codeAvailable(String code, {String? excludeId}) async {
    final res = await api.get<Json>('/employees/check-code', query: {
      'code': code.trim(),
      'excludeId': ?excludeId,
    });
    return res['available'] == true;
  }

  Future<Json> create(Json body) => api.post<Json>('/employees', body: body);

  Future<Json> update(String id, Json body) =>
      api.put<Json>('/employees/$id', body: body);

  Future<Json> changeStatus(String id, String status,
          {String? reason, String? effectiveAt}) =>
      api.patch<Json>('/employees/$id/status', body: {
        'status': status,
        if (reason != null && reason.isNotEmpty) 'reason': reason,
        'effectiveAt': ?effectiveAt,
      });

  Future<Json> remove(String id, {String? reason}) async {
    final r = reason == null ? '' : '?reason=${Uri.encodeQueryComponent(reason)}';
    return api.delete<Json>('/employees/$id$r');
  }

  // --- login account --------------------------------------------------------
  Future<Json> loginInfo(String id) =>
      api.get<Json>('/employees/$id/login-info');

  Future<Json> setUsername(String id, String username) =>
      api.patch<Json>('/employees/$id/username', body: {'username': username});

  Future<Json> setLocked(String id, bool locked) => api
      .post<Json>('/employees/$id/account/${locked ? 'lock' : 'unlock'}');

  Future<Json> resetPassword(String id, String password) => api
      .post<Json>('/employees/$id/credentials/reset', body: {'password': password});

  // --- payroll --------------------------------------------------------------
  Future<Json> payrollConfig(String id) =>
      api.get<Json>('/employees/$id/payroll-config');

  Future<Json> savePayrollConfig(String id, Json body) =>
      api.put<Json>('/employees/$id/payroll-config', body: body);

  Future<Json> previewPayrollConfig(String id, Json body) =>
      api.post<Json>('/employees/$id/payroll-config/preview', body: body);

  Future<List<Json>> payrollHistory(String id) async {
    final res = await api.get<List<dynamic>>('/employees/$id/payroll-history');
    return res.map((e) => (e as Map).cast<String, dynamic>()).toList();
  }

  // --- import ---------------------------------------------------------------
  Future<List<int>> downloadImportTemplate() async {
    try {
      final res = await api.dio.get<List<int>>(
        '/employee-import/template',
        options: Options(responseType: ResponseType.bytes),
      );
      return res.data ?? const [];
    } on DioException catch (e) {
      throw ApiError.fromDio(e);
    }
  }

  Future<ImportPreview> importPreview(List<int> bytes, String fileName) async {
    final res = await _upload('/employee-import/preview', bytes, fileName);
    return ImportPreview(res);
  }

  Future<Json> importCommit(List<int> bytes, String fileName, String jobId) =>
      _upload('/employee-import/commit', bytes, fileName, fields: {
        'jobId': jobId,
        'backupConfirmed': 'true',
      });

  Future<List<Json>> importJobs() async {
    final res = await api.get<List<dynamic>>('/employee-import/jobs');
    return res.map((e) => (e as Map).cast<String, dynamic>()).toList();
  }

  Future<Json> _upload(String path, List<int> bytes, String fileName,
      {Map<String, String> fields = const {}}) async {
    try {
      final form = FormData.fromMap({
        ...fields,
        'file': MultipartFile.fromBytes(bytes, filename: fileName),
      });
      final res = await api.dio.post<Json>(path, data: form);
      return res.data ?? {};
    } on DioException catch (e) {
      throw ApiError.fromDio(e);
    }
  }
}

final employeesRepoProvider =
    Provider((ref) => EmployeesRepository(ref.watch(apiClientProvider)));

class EmployeeQueryNotifier extends Notifier<EmployeeQuery> {
  @override
  EmployeeQuery build() => const EmployeeQuery();
  void set(EmployeeQuery q) => state = q;
}

final employeeQueryProvider =
    NotifierProvider<EmployeeQueryNotifier, EmployeeQuery>(
        EmployeeQueryNotifier.new);

final employeesListProvider = FutureProvider.autoDispose<EmployeePage>(
  (ref) => ref
      .watch(employeesRepoProvider)
      .list(ref.watch(employeeQueryProvider)),
  retry: (_, _) => null,
);

final employeeDetailProvider =
    FutureProvider.autoDispose.family<Json, String>(
  (ref, id) => ref.watch(employeesRepoProvider).get(id),
  retry: (_, _) => null,
);
