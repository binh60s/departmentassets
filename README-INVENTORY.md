# Department Assets – Module kiểm kê cho GLPI

Module bổ sung quy trình kiểm kê tài sản cho GLPI 10.0.x. Module hoạt động cùng danh sách tài sản và cấu hình cột sẵn có của GLPI; không thay thế hoặc sửa GLPI Core.

## Chức năng chính

- Tạo đợt kiểm kê và chụp snapshot danh sách tài sản tại thời điểm bắt đầu.
- Tổ chức phiếu kiểm kê (Sheet) theo Entity.
- Ghi nhận kết quả kiểm tra Có/Không và ghi chú cho từng tài sản.
- Lưu người thực hiện và thời điểm lưu gần nhất của từng Sheet.
- Xác nhận Sheet, khóa Sheet đã xác nhận và chốt đợt khi tất cả Sheet đã hoàn tất.
- Rà soát phạm vi trước khi tạo snapshot; hỗ trợ loại trừ và khôi phục tài sản hoặc Entity trong giai đoạn Nháp.
- Ghi nhận nội bộ sau kiểm kê (BM-09), gắn với đợt kiểm kê và có thể liên kết nhiều tài sản snapshot hoặc đối tượng nhập tự do.
- Xem báo cáo, in từ trình duyệt và xuất dữ liệu CSV UTF-8.

## Mô hình dữ liệu

Module sử dụng các bảng riêng để lưu hồ sơ kiểm kê:

| Bảng | Mục đích |
|---|---|
| `inventories` | Đợt kiểm kê, trạng thái và thông tin snapshot/khóa |
| `inventory_sheets` | Phiếu kiểm kê theo Entity |
| `inventory_assets` | Snapshot tài sản, gồm Entity, người sử dụng, vị trí, serial và dữ liệu JSON |
| `inventory_relations` | Quan hệ máy tính – thiết bị ngoại vi lấy từ GLPI |
| `inventory_results` | Kết quả kiểm tra và ghi chú |
| `inventory_discoveries` | Dữ liệu phát hiện ngoài snapshot theo thiết kế cũ; giữ nguyên trong DB nhưng không còn hiển thị/tạo mới qua BM-09 |
| `inventory_documents` | Liên kết hồ sơ kiểm kê với Documents của GLPI |
| `inventory_approvals` | Thông tin xác nhận |
| `inventory_actions` | Dữ liệu công việc BM-09 cũ; được giữ lại để bảo toàn lịch sử, không còn dùng cho ghi nhận mới |
| `inventory_notes` | Nội dung ghi nhận quản lý sau kiểm kê, gắn với một đợt kiểm kê |
| `note_items` | Nhiều đối tượng liên quan của mỗi ghi nhận: tài sản snapshot hoặc nhãn text tự do |
| `inventory_logs` | Nhật ký thao tác |
| `inventory_exclusions`, `inventory_sheet_exclusions` | Phạm vi tài sản/Sheet bị loại trừ trong giai đoạn Nháp |

## Quy trình kiểm kê

1. Tạo đợt ở trạng thái **Nháp**.
2. Mở chức năng rà soát phạm vi để kiểm tra số lượng tài sản theo Entity, quyền truy cập và các liên kết máy tính – thiết bị ngoại vi.
3. Nếu cần, loại trừ tài sản hoặc Entity khỏi phạm vi; thao tác loại trừ yêu cầu ghi lý do và có thể được khôi phục khi đợt còn ở trạng thái Nháp.
4. Xác nhận phạm vi hợp lệ và tạo snapshot. Mỗi tài sản được đưa vào Sheet theo Entity gốc của chính tài sản đó.
5. Người kiểm kê cập nhật kết quả Có/Không và ghi chú, sau đó lưu Sheet.
6. Người có thẩm quyền xác nhận Sheet. Sheet đã xác nhận sẽ khóa việc cập nhật; khi cần, người quản lý có quyền phù hợp có thể mở khóa khi đợt vẫn còn mở.
7. Chốt đợt khi có ít nhất một Sheet và tất cả Sheet đều đã được xác nhận.
8. Sau khi chốt, người quản lý sử dụng BM-09 để ghi chú các vấn đề, nhận xét hoặc nội dung cần lưu tâm. BM-09 không giao việc, không quản lý tiến độ và không làm thay đổi Snapshot/BM-08. Công việc cần thực hiện, chỉ đạo, trao đổi và kết quả xử lý được quản lý bằng GLPI Ticket hoặc quy trình nghiệp vụ phù hợp.

## Nguyên tắc dữ liệu và an toàn

- Snapshot là bản chụp tại thời điểm tạo; không tự đồng bộ khi tài sản GLPI thay đổi sau đó.
- Sau khi tạo snapshot, danh sách tài sản, Entity và quan hệ thuộc snapshot không được tự ý thay đổi.
- BM-09 chỉ cho phép liên kết tài sản thuộc snapshot của chính đợt kiểm kê; các đối tượng khác (phòng ban, người dùng, vị trí hoặc mô tả tự do) được lưu nguyên văn dạng text.
- Tài sản được liên kết bằng ID bản ghi trong snapshot, không phụ thuộc ID/tình trạng hiện tại của tài sản GLPI.
- Mỗi ghi nhận BM-09 thuộc một đợt kiểm kê và có thể liên kết nhiều tài sản snapshot cùng nhiều dòng text tự do.
- Quyền tạo BM-09 cấp cho profile Trưởng phòng, Head-Manager và Super-Admin; người tạo là người duy nhất được sửa/xóa ghi nhận của mình. Mọi thao tác vẫn chịu phạm vi Entity GLPI.
- Các thao tác loại trừ trong giai đoạn Nháp chỉ thay đổi phạm vi kiểm kê, không sửa hoặc xóa tài sản GLPI.
- Module không thay đổi quyền Documents của GLPI. Tài liệu liên kết tiếp tục chịu sự kiểm soát quyền truy cập của GLPI.
- Chốt đợt sẽ khóa dữ liệu kiểm kê để tra cứu; hồ sơ lịch sử được giữ lại.
- Gỡ cài đặt module không xóa các bảng và dữ liệu kiểm kê. Việc xóa dữ liệu phải là thao tác quản trị riêng, có sao lưu và phê duyệt.

## Cấu hình / Thông số tài sản

Từ phiên bản 1.0.21:

- Snapshot mới lưu giá trị cấu hình trong khóa `configuration` của `snapshot_json`. Snapshot cũ không có khóa này vẫn được hiển thị an toàn với nội dung trống.
- Computer sử dụng thông tin tổng hợp từ Computer Summary (Model, CPU, RAM, HDD và SSD).
- Monitor và CCDC Generic Object sử dụng trường `comment` hiện có làm nội dung cấu hình/thông số.
- Các loại tài sản khác không có nội dung cấu hình/thông số riêng thì để trống.
- Danh sách CCDC có Search Option **Cấu hình/Thông số** ánh xạ đến trường `comment`; không cần thêm cột dữ liệu riêng vào bảng Generic Object.
- Không sửa GLPI Core.

## Cài đặt và cập nhật

1. Xác nhận phiên bản GLPI và phiên bản module tương thích trước khi triển khai.
2. Sao lưu database GLPI và thư mục module.
3. Cập nhật mã nguồn vào thư mục `plugins/departmentassets`.
4. Thực hiện đúng cơ chế cập nhật/migration được ghi trong hướng dẫn của phiên bản đích. Không tự ý Uninstall/Install hoặc chạy migration thủ công nếu chưa xác định rõ yêu cầu của phiên bản.
5. Kiểm tra trạng thái plugin, cấu trúc bảng và các chức năng chính sau cập nhật trước khi đưa vào sử dụng.

**Lưu ý:** Một số phiên bản cũ có thay đổi schema hoặc chuyển đổi dữ liệu. Khi nâng cấp từ phiên bản cũ, cần đọc ghi chú phát hành tương ứng và thử nghiệm trên bản sao hệ thống trước khi cập nhật môi trường đang vận hành.

## Quyền truy cập

Module dùng quyền riêng kết hợp phạm vi Entity của GLPI. Quyền tạo ghi nhận BM-09 được cấp cho Trưởng phòng, Head-Manager và Super-Admin. Mỗi ghi nhận chỉ người tạo được sửa hoặc xóa; người có quyền xem trong phạm vi Entity được phép có thể xem ghi nhận. Các thao tác quản trị đợt, tạo snapshot, xác nhận và chốt đợt tiếp tục dùng các quyền kiểm kê hiện có.

---

Module được thiết kế cho GLPI 10.0.x. Hãy kiểm tra ghi chú phát hành của phiên bản đang sử dụng trước mỗi lần nâng cấp.
