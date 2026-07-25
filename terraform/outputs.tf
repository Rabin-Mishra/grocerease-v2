output "server_public_ip" {
  description = "Public Elastic IP address of EC2 Application Server"
  value       = aws_eip.app_eip.public_ip
}

output "rds_endpoint" {
  description = "PostgreSQL Database Connection Endpoint"
  value       = aws_db_instance.postgres.endpoint
}

output "s3_bucket_name" {
  description = "S3 Media Storage Bucket Name"
  value       = aws_s3_bucket.media_bucket.bucket
}

output "ssh_connection_command" {
  description = "Command to SSH into application server"
  value       = "ssh ubuntu@${aws_eip.app_eip.public_ip}"
}
