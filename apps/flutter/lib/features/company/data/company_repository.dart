import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';

typedef Json = Map<String, dynamic>;

/// Core company columns editable via PUT /company (contract C3).
const kCompanyFields = <(String, String)>[
  ('logoUrl', 'Company logo URL'),
  ('name', 'Company name'),
  ('legalName', 'Legal name'),
  ('email', 'Company email'),
  ('phone', 'Contact numbers'),
  ('website', 'Website'),
  ('addressLine1', 'Address line 1'),
  ('addressLine2', 'Address line 2'),
  ('city', 'City'),
  ('state', 'State'),
  ('pincode', 'Pincode'),
  ('country', 'Country'),
  ('gstin', 'GST number'),
  ('pan', 'PAN number'),
  ('registrationNo', 'Registration number'),
];

/// Employee-visibility switches (setting `company.field_visibility`).
const kVisibilityFields = <(String, String)>[
  ('logo', 'Company Logo'),
  ('name', 'Company Name'),
  ('email', 'Company Email'),
  ('phone', 'Contact Numbers'),
  ('website', 'Website'),
  ('gstin', 'GST Number'),
  ('pan', 'PAN Number'),
  ('cin', 'CIN Number'),
  ('registrationNo', 'Registration Number'),
  ('address', 'Address'),
  ('branches', 'Branches'),
  ('description', 'Company Description'),
  ('industry', 'Industry'),
  ('companyType', 'Company Type'),
  ('foundedDate', 'Founded Date'),
  ('socialLinks', 'Social Links'),
  ('bankDetails', 'Bank Details'),
  ('upi', 'UPI'),
];

const kVisibilityKey = 'company.field_visibility';

class CompanyRepository {
  CompanyRepository(this.api);
  final ApiClient api;

  Future<Json> get() => api.get<Json>('/company');

  /// Body must only contain the C3 keys (unknown keys are rejected).
  Future<Json> update(Json company) => api.put<Json>('/company', body: {
        for (final (k, _) in kCompanyFields)
          if (company[k] != null) k: company[k],
      });

  Future<List<Json>> settings() async => (await api.get<List<dynamic>>(
          '/company/settings'))
      .map((e) => (e as Map).cast<String, dynamic>())
      .toList();

  Future<List<Json>> saveSettings(Map<String, dynamic> values) async =>
      (await api.put<List<dynamic>>('/company/settings',
              body: {'settings': values}))
          .map((e) => (e as Map).cast<String, dynamic>())
          .toList();

  Future<List<Json>> policies() async => (await api.get<List<dynamic>>(
          '/company/policies'))
      .map((e) => (e as Map).cast<String, dynamic>())
      .toList();

  Future<Json> setPolicyEnabled(String code, bool enabled) =>
      api.put<Json>('/company/policies/$code', body: {'isEnabled': enabled});
}

final companyRepoProvider =
    Provider((ref) => CompanyRepository(ref.watch(apiClientProvider)));
